"""CI quality gate: re-evaluates the committed model on the official KDDTest+ split.

Ring et al. (2019) recommend reporting results on a data set's predefined test
split, and the main weakness of this model is attack types that never appear in
training. This gate fails the build (exit code 1) when the committed model is
worse than the limits in quality_gate.json, so a retrained model that loses
novel-attack recall, or raises false alarms, cannot be merged unnoticed.

    python backend/quality_gate.py

KDDTest+ (about 3 MB) is downloaded into data/ when it is missing, as in the
training notebook. On GitHub Actions the result table is also written to the
job summary.
"""
from pathlib import Path
import json
import os
import sys
import urllib.request

import joblib
import numpy as np
import pandas as pd

BACKEND = Path(__file__).resolve().parent
ROOT = BACKEND.parent
sys.path.insert(0, str(BACKEND))
import hybrid_model  # noqa: E402,F401  (needed to unpickle the bundle)

TEST_CSV = ROOT / "data" / "nsl_kdd_test.csv"
TEST_URL = "https://raw.githubusercontent.com/defcom17/NSL_KDD/master/KDDTest%2B.txt"
COLUMNS = [
    "duration", "protocol_type", "service", "flag", "src_bytes", "dst_bytes", "land",
    "wrong_fragment", "urgent", "hot", "num_failed_logins", "logged_in", "num_compromised",
    "root_shell", "su_attempted", "num_root", "num_file_creations", "num_shells",
    "num_access_files", "num_outbound_cmds", "is_host_login", "is_guest_login", "count",
    "srv_count", "serror_rate", "srv_serror_rate", "rerror_rate", "srv_rerror_rate",
    "same_srv_rate", "diff_srv_rate", "srv_diff_host_rate", "dst_host_count",
    "dst_host_srv_count", "dst_host_same_srv_rate", "dst_host_diff_srv_rate",
    "dst_host_same_src_port_rate", "dst_host_srv_diff_host_rate", "dst_host_serror_rate",
    "dst_host_srv_serror_rate", "dst_host_rerror_rate", "dst_host_srv_rerror_rate",
    "attack_type", "difficulty_level",
]


def load_test_split():
    if not TEST_CSV.exists():
        print("Downloading KDDTest+ ...")
        TEST_CSV.parent.mkdir(exist_ok=True)
        with urllib.request.urlopen(TEST_URL, timeout=120) as response:
            pd.read_csv(response, header=None, names=COLUMNS).to_csv(TEST_CSV, index=False)
    return pd.read_csv(TEST_CSV)


def compute_metrics(predicted_attack, attack_type, seen_types):
    """Metrics on KDDTest+ from boolean predictions and the true attack_type column."""
    predicted_attack = np.asarray(predicted_attack, dtype=bool)
    attack_type = pd.Series(attack_type).reset_index(drop=True)
    is_attack = (attack_type != "normal").to_numpy()
    unseen = (is_attack & ~attack_type.isin(seen_types)).to_numpy()
    true_pos = int((predicted_attack & is_attack).sum())
    precision = true_pos / max(int(predicted_attack.sum()), 1)
    recall = true_pos / max(int(is_attack.sum()), 1)
    return {
        "accuracy": float((predicted_attack == is_attack).mean()),
        "f1": 2 * precision * recall / (precision + recall) if precision + recall else 0.0,
        "recall": recall,
        "unseen_attack_recall": float(predicted_attack[unseen].mean()) if unseen.any() else 0.0,
        "false_alarm_rate": float(predicted_attack[~is_attack].mean()),
    }


def check(metrics, limits):
    """Returns a list of (name, value, rule, passed) rows."""
    rows = []
    for name, limit in limits.items():
        kind, metric = name.split("_", 1)  # "min_accuracy" -> ("min", "accuracy")
        value = metrics[metric]
        passed = value >= limit if kind == "min" else value <= limit
        rows.append((metric, value, f"{'>=' if kind == 'min' else '<='} {limit}", passed))
    return rows


def main():
    bundle = joblib.load(BACKEND / "models" / "model_bundle.joblib")
    limits = json.loads((BACKEND / "quality_gate.json").read_text(encoding="utf-8"))["limits"]
    test = load_test_split()
    predicted = bundle["pipeline"].predict(test[bundle["features"]]) == bundle["positive_class"]
    metrics = compute_metrics(predicted, test["attack_type"], set(bundle["seen_attack_types"]))
    rows = check(metrics, limits)

    lines = [f"### Model quality gate: model v{bundle['model_version']} on KDDTest+ "
             f"({len(test):,} records)", "",
             "| Metric | Value | Rule | Result |", "|---|---|---|---|"]
    lines += [f"| {m} | {v:.4f} | {r} | {'PASS' if ok else 'FAIL'} |" for m, v, r, ok in rows]
    report = "\n".join(lines)
    print(report)
    if os.environ.get("GITHUB_STEP_SUMMARY"):
        with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as summary:
            summary.write(report + "\n")
    if not all(ok for *_, ok in rows):
        print("FAIL: model quality gate")
        return 1
    print("PASS: model quality gate")
    return 0


if __name__ == "__main__":
    sys.exit(main())
