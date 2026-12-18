# Network Intrusion Detection: Full-Stack ML Application

A hybrid scikit-learn model that classifies a network connection record as **`attack`** or **`normal`**. It runs as three Docker containers: an **Angular 22** form behind nginx, a **PHP 8.3 API gateway**, and a **Flask ML service**. **GitHub Actions** tests each part and the composed stack, **Ansible** deploys it to **AWS EC2** and configures the containers, and the research is written up as an IEEE-format **LaTeX paper** ([paper/main.pdf](paper/main.pdf)).

> Research and teaching prototype only. This is not a production intrusion detection system.

**Novelty (model v2.0):** a Logistic Regression classifier is combined with a PCA novelty detector fitted only on normal traffic, which raises recall on attack types never seen in training from 0.256 to 0.704. A CI quality gate re-checks this on the official `KDDTest+` split on every push. See [Novelty](#novelty-hybrid-detector-and-ci-quality-gate).

| | |
|---|---|
| Problem type | Binary classification (`attack` / `normal`) |
| Dataset | NSL-KDD `KDDTrain+` (125,973 rows × 43 columns) plus the official `KDDTest+` (22,544 rows) |
| Model (v2.0) | `HybridIntrusionDetector` ([backend/hybrid_model.py](backend/hybrid_model.py)): sklearn `Pipeline` (`log1p` + `StandardScaler` for 37 numeric, `OneHotEncoder` for 3 categorical, `LogisticRegression`) + PCA reconstruction-error novelty detector |
| Model artifact | `backend/models/model_bundle.joblib`, with keys `pipeline`, `features`, `task`, `model_version` (+ `classes`, `schema`, `metrics`, `dataset_profile`, `novelty`, `seen_attack_types`) |
| Training notebook | `notebooks/train_model.ipynb` |
| Versions | Python 3.12, scikit-learn 1.9.1, PHP 8.3, Node.js 24 LTS (CI), Angular CLI 22.2, Docker Compose v2, Ansible |
| GitHub repo | https://github.com/Mohsin00sudo/DevOps_lab |
| GitHub Pages | https://mohsin00sudo.github.io/DevOps_lab/ *(static UI only)* |

## Architecture

```
Browser ──HTTP──> ids-frontend ──/api/*──> ids-php-api ──JSON──> ids-ml-service
                  nginx + Angular          PHP 8.3 gateway       Flask + hybrid model v2.0
                  (only public port)       CORS, validation,     schema validation, LR classifier
                                           request ids, SQLite   OR PCA novelty flag
                                           prediction history
                  └──────────── Docker Compose network (local PC or AWS EC2) ────────────┘

git push / PR ─> backend-ci.yml     ML tests + model quality gate on KDDTest+ | PHP gateway tests
              ─> frontend-ci.yml    Angular build + unit tests
              ─> integration-e2e.yml compose up, end-to-end tests, Ansible idempotency check
              ─> pages.yml          static Angular on GitHub Pages (prediction disabled)
Ansible: setup_ec2.yml (deploy on EC2) · install_monitoring.yml (htop, curl, ps in every container)
```

### PHP API gateway (`php-api/`)

| Endpoint | Purpose |
|---|---|
| `GET /api/health` | Gateway status + the ML service's health and dataset profile (503 if the ML service is down) |
| `POST /api/predict` | Validates the body (non-empty JSON object, ≤ 64 KB, ≤ 100 fields), forwards it to Flask, adds `gateway.request_id` and `latency_ms`, logs the outcome |
| `GET /api/history?limit=20` | Latest predictions from SQLite (outcome only, never the 40 input features) |
| `OPTIONS /api/*` | CORS preflight (`204`, origin from `CORS_ORIGIN`) |

Flask schema errors (missing field, bad category, out of range) pass through as HTTP 400; an unreachable ML service becomes HTTP 502.

## Model provenance

* **Data:** NSL-KDD, distributed by the Canadian Institute for Cybersecurity, University of New Brunswick (https://www.unb.ca/cic/datasets/nsl.html). It enhances KDD CUP 99 by removing duplicate records and ships with predefined training and test subsets (Ring et al., 2019). The records are **simulated military-network traffic and contain no personal data**. The training notebook downloads the raw files into `data/`. They are not committed; only the one-row `data/sample_inputs.csv` is.
* **Target:** `attack_type == "normal"` becomes `normal`, and every other attack type becomes `attack`.
* **Excluded:** `attack_type` (the target), `difficulty_level` (dataset metadata that would leak information), and `num_outbound_cmds` (always 0).
* **Split:** the official predefined `KDDTrain+` / `KDDTest+` split is the benchmark, as Ring et al. (2019, Section VII) recommend. A stratified 80/20 split of `KDDTrain+` is used only as an internal sanity check: a random split puts records of the same attack on both sides and overstates generalisation. The preprocessing is fitted on the training rows only and saved inside the pipeline.

| Split | Model | Accuracy | Precision (attack) | Recall (attack) | F1 | ROC-AUC* |
|---|---|---|---|---|---|---|
| **Official KDDTest+ (benchmark)** | LR only (v1.0) | 0.745 | 0.913 | 0.610 | 0.731 | 0.801 |
| **Official KDDTest+ (benchmark)** | **Hybrid (v2.0)** | **0.851** | **0.918** | **0.810** | **0.861** | 0.801 |
| Validation, random 20% of KDDTrain+ (sanity check only) | LR only (v1.0) | 0.986 | 0.986 | 0.984 | 0.985 | 0.998 |
| Validation, random 20% of KDDTrain+ (sanity check only) | Hybrid (v2.0) | 0.964 | 0.938 | 0.988 | 0.962 | 0.998 |

\* ROC-AUC uses the classifier's attack probability; the novelty part is a yes/no flag.

`KDDTest+` contains **17 attack types that never appear in training** (for example `mailbomb`, `apache2` and `processtable`). Splitting its records by whether their attack type was seen in training shows where the gap comes from, and what the novelty detector adds:

| KDDTest+ subset | Records | Attack types | LR only (v1.0) | Hybrid (v2.0) |
|---|---|---|---|---|
| Attack types seen in training (recall) | 9,083 | 20 | 75.6% | 85.4% |
| Attack types never seen in training (recall) | 3,750 | 17 | 25.6% | **70.4%** |
| Normal traffic (false-alarm rate) | 9,711 | — | 7.7% | 9.6% |

The plain classifier detects only about one in four novel attacks, and the random validation split (0.984 recall) hides this completely. The hybrid detector catches about seven in ten, at the cost of 1.9 percentage points more false alarms. On the random validation split it looks slightly *worse* (0.964 vs 0.986 accuracy), because that split contains no new attack types for it to catch: this is exactly the effect Ring et al. (2019) warn about.

## Novelty: hybrid detector and CI quality gate

**Problem addressed.** Ring et al. (2019) stress that new attack scenarios appear continuously and that evaluations should use predefined splits that test generalisation. On the predefined `KDDTest+` split, the v1.0 classifier missed 74% of attack types it had never seen.

**1. Hybrid detector** ([backend/hybrid_model.py](backend/hybrid_model.py), notebook section 4b)

* The Logistic Regression pipeline is unchanged and still recognises known attack types.
* A novelty detector is fitted on **normal training rows only**: the records are embedded with the pipeline's fitted preprocessing, and PCA keeps the 21 components that explain 95% of the variance of normal traffic. The anomaly score is the squared reconstruction error.
* The alarm threshold (7.006) is the 95th percentile of the scores of **normal validation rows**, a fixed 5% false-alarm budget. Neither the threshold nor the 95% variance rule was tuned on `KDDTest+`.
* Decision: `attack` if the classifier says attack **or** the anomaly score is above the threshold.
* `POST /predict` returns a `novelty` object (`anomaly_score`, `threshold`, `flagged`), and the Angular result panel shows it. Example: a `mailbomb` record from `KDDTest+` is rated 97% `normal` by the classifier, but its anomaly score of 9.18 is above the threshold, so the final prediction is `attack`.

**2. Model quality gate in CI** ([backend/quality_gate.py](backend/quality_gate.py), [backend/quality_gate.json](backend/quality_gate.json))

The `backend` CI job downloads `KDDTest+`, re-evaluates the committed model, writes the table to the GitHub Actions job summary, and **fails the build** if any limit is broken:

| Metric on KDDTest+ | Limit | v1.0 LR only | v2.0 hybrid |
|---|---|---|---|
| Accuracy | ≥ 0.80 | 0.745 | 0.851 |
| F1 (attack) | ≥ 0.80 | 0.731 | 0.861 |
| Recall on unseen attack types | ≥ 0.60 | 0.256 | 0.704 |
| False-alarm rate | ≤ 0.12 | 0.077 | 0.096 |
| **Gate result** | | **FAIL** | **PASS** |

A retrained model that loses novel-attack recall, or raises false alarms, therefore cannot reach `main` unnoticed. Run it locally with `python backend\quality_gate.py`.

### Dataset assessment (Ring et al., 2019)

Ring et al. (2019) define 15 properties in five categories for judging an intrusion detection data set. Their values for NSL-KDD, and what they mean here:

| Category | Property | NSL-KDD | Consequence |
|---|---|---|---|
| General information | Year of creation | 1998 | Concept drift: results do not transfer to modern traffic |
| | Public availability / normal traffic / attacks | yes / yes / yes | Reproducible; detection and false-alarm rates can both be measured |
| Nature of the data | Format | other (connection records with derived attributes) | Cannot be computed directly from live packets or flows |
| | Anonymity | none | No personal data; the sample payload is safe to publish |
| Data volume | Count | about 150,000 data points | 125,973 train + 22,544 test rows |
| Recording environment | Kind of traffic / network / complete | emulated / small network / yes | Not captured in a production network |
| Evaluation | Predefined splits | yes | `KDDTest+` is the benchmark |
| | Balanced | no (across attack types) | The binary target is close to balanced: 53.5% normal / 46.5% attack |
| | Labeled | yes | Supervised learning is possible |

These properties are saved in the model bundle (`dataset_profile`) and returned by `GET /health`, so every client can see what the model was trained on. The survey recommends more recent data sets (CICIDS 2017, CIDDS-001, UGR'16, UNSW-NB15) for general evaluations. NSL-KDD is kept because it meets the lab's size and privacy constraints, and its age is reported as a limitation.

## Input schema (40 features, in this exact order)

| Group | Features | Type / range |
|---|---|---|
| Basic connection | `duration`, `protocol_type`, `service`, `flag`, `src_bytes`, `dst_bytes`, `land`, `wrong_fragment`, `urgent` | `protocol_type` has 3 options, `service` has 70, `flag` has 11; numbers ≥ 0; `land` is 0/1 |
| Content | `hot`, `num_failed_logins`, `logged_in`, `num_compromised`, `root_shell`, `su_attempted`, `num_root`, `num_file_creations`, `num_shells`, `num_access_files`, `is_host_login`, `is_guest_login` | counts ≥ 0; the 0/1 flags are capped at 1 |
| Time-based (2 s window) | `count`, `srv_count`, `serror_rate`, `srv_serror_rate`, `rerror_rate`, `srv_rerror_rate`, `same_srv_rate`, `diff_srv_rate`, `srv_diff_host_rate` | counts 0–511; rates 0–1 |
| Host-based (100 connections) | `dst_host_count`, `dst_host_srv_count`, `dst_host_same_srv_rate`, `dst_host_diff_srv_rate`, `dst_host_same_src_port_rate`, `dst_host_srv_diff_host_rate`, `dst_host_serror_rate`, `dst_host_srv_serror_rate`, `dst_host_rerror_rate`, `dst_host_srv_rerror_rate` | counts 0–255; rates 0–1 |

The schema (options and ranges) is stored inside the model bundle. `backend/export_schema.py` generates `frontend/src/app/feature-schema.ts` from it, so the form and the model cannot drift apart. The API rejects missing or extra fields, unknown categories, non-numeric values and out-of-range values with HTTP 400.

## Project structure

```
.
├── backend/                   ML service (Flask + model), Dockerfile, .dockerignore
│   ├── app.py                 GET /health (+ dataset profile), POST /predict (+ novelty score)
│   ├── hybrid_model.py        HybridIntrusionDetector: LR classifier + PCA novelty detector
│   ├── quality_gate.py        CI gate: re-evaluates the model on KDDTest+ (limits in quality_gate.json)
│   ├── models/model_bundle.joblib
│   └── tests/                 test_api.py, test_structure.py, test_quality_gate.py
├── php-api/                   PHP API gateway
│   ├── public/index.php       front controller
│   ├── src/                   Gateway.php, MlClient.php, HistoryStore.php
│   ├── tests/run_tests.php    23 unit tests with a fake ML service
│   └── Dockerfile, docker/apache-site.conf, .dockerignore
├── frontend/                  Angular 22 app, multi-stage Dockerfile, nginx.conf, .dockerignore
├── ansible/                   inventory.ini, setup_ec2.yml, install_monitoring.yml, requirements.yml
├── scripts/e2e_test.sh        end-to-end checks through nginx -> PHP -> Flask
├── paper/                     main.tex (IEEEtran), references.bib, main.pdf
├── docs/DEPLOY_EC2.md         step-by-step AWS EC2 deployment
├── compose.yaml, .env.example
├── data/sample_inputs.csv, notebooks/train_model.ipynb
└── .github/workflows/         backend-ci.yml, frontend-ci.yml, integration-e2e.yml, pages.yml
```

## Prerequisites

**For Docker (recommended):** Git and Docker Desktop. That is all.

**Without Docker:** Git, Python 3.12 (`py -3.12`), PHP 8.3 with the `curl` and `pdo_sqlite` extensions, and **Node.js 24 LTS** with npm. Angular 22 supports Node `^22.22.3 || ^24.15.0 || >=26`. Odd-numbered versions such as 25 only produce a warning.

## Installation (Windows PowerShell, from the project root)

```powershell
py -3.12 -m venv .venv
.\.venv\Scripts\Activate.ps1          # if blocked: Set-ExecutionPolicy -Scope Process RemoteSigned
python -m pip install --upgrade pip
python -m pip install -r backend\requirements.txt
cd frontend; npm ci; cd ..
```

Optional, to retrain the model: `python -m pip install matplotlib nbclient ipykernel`. Then run `notebooks/train_model.ipynb` with the `.venv` kernel, followed by `python backend\make_payload.py` and `python backend\export_schema.py`.

## Running with Docker (recommended)

```powershell
copy .env.example .env          # Linux/macOS: cp .env.example .env
docker compose up --build -d    # first build takes a few minutes
docker compose ps               # ids-ml-service, ids-php-api, ids-frontend: all healthy
```

Open http://localhost:4200 (or the `FRONTEND_PORT` in `.env`), click **Load sample record**, then **Run local prediction**. The sample returns `attack` with about 98.7% probability, and the result shows the PHP gateway's request id and latency. Stop with `docker compose down`.

If a port is taken (`ports are not available`), change `FRONTEND_PORT` in `.env`. After a code change run `docker compose up --build -d` again: code is copied into the images at build time.

## Running without Docker (three terminals)

| Terminal | Folder | Command |
|---|---|---|
| 1 — Flask ML service | project root | `.\.venv\Scripts\Activate.ps1` then `python backend\app.py` |
| 2 — PHP gateway | project root | `php -S 127.0.0.1:8000 php-api/public/index.php` |
| 3 — Angular | `frontend` | `npx ng serve --open --proxy-config proxy.conf.json` |

The Angular dev proxy sends `/api/*` to the PHP gateway on port 8000, which calls Flask on port 5000.

## Tests

```powershell
python -m pytest -q backend\tests        # 11 ML service tests
python backend\test_pipeline.py          # direct inference = notebook output
python backend\quality_gate.py           # model quality gate on KDDTest+
php php-api\tests\run_tests.php          # 23 PHP gateway tests (no server needed)
bash scripts/e2e_test.sh                 # 9 end-to-end checks against the running stack (BASE_URL=http://localhost:4200)
cd frontend; npm run build; npx ng test --watch=false
```

## CI/CD

Each workflow reports its own status on every push and pull request to `main`:

| Workflow | Jobs and checks |
|---|---|
| `backend-ci.yml` | **ml-service**: structure test, API tests, notebook parity, gate unit tests, **model quality gate** on KDDTest+. **php-api**: `php -l`, 23 gateway tests |
| `frontend-ci.yml` | `npm ci`, production build, Angular unit tests, `angular-build` artifact |
| `integration-e2e.yml` | `docker compose up --build --wait`, `scripts/e2e_test.sh` through nginx → PHP → Flask, check that port 5000 is private, Ansible monitoring playbook run twice (second run must report `changed=0`) |
| `pages.yml` | Static Angular build on GitHub Pages (**Settings → Pages → Source → GitHub Actions**). Pages cannot run PHP or Python, so prediction is disabled there |

The model bundle is committed because it was trained on public, non-personal data, so every runner can test it.

## Deployment on AWS EC2 and Ansible

See **[docs/DEPLOY_EC2.md](docs/DEPLOY_EC2.md)**. In short: launch an Ubuntu 24.04 instance with a security group that opens SSH (your IP) and HTTP (80), then on the instance:

```bash
sudo apt-get update && sudo apt-get install -y ansible git
git clone https://github.com/Mohsin00sudo/DevOps_lab.git && cd DevOps_lab/ansible
ansible-galaxy collection install -r requirements.yml
ansible-playbook setup_ec2.yml            # Docker, swap, clone, .env, compose up, health probe
# log out and in again (docker group), then:
ansible-playbook install_monitoring.yml   # run twice: the second run reports changed=0
```

## Research paper

`paper/main.tex` uses the IEEE conference class (`IEEEtran`). On Overleaf: **New Project → Upload Project** with `main.tex` and `references.bib`. The committed `paper/main.pdf` was built locally with the article fallback layout; recompile on Overleaf for the exact IEEE layout.

## Ethics and limitations

NSL-KDD reflects emulated traffic from 1998 (Ring et al., 2019). It is a benchmark, not a representative sample of modern networks. The model must not be used to block or flag real traffic. Its probabilities are not calibrated security risk scores, and even the hybrid model misses about 30% of attack types never seen in training (recall 0.704) while raising false alarms on 9.6% of normal traffic. The novelty detector flags *unusual* traffic, which is not always malicious.

## Reference

M. Ring, S. Wunderlich, D. Scheuring, D. Landes and A. Hotho, "A survey of network-based intrusion detection data sets," *Computers & Security*, vol. 86, pp. 147–167, 2019. https://doi.org/10.1016/j.cose.2019.06.005
