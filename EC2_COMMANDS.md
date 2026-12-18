# EC2 commands (temporary file, delete after deployment)

Paste in the EC2 terminal with **Ctrl + Shift + V**. Run one block at a time.

## 1. Install Ansible and Git
```bash
sudo apt-get update && sudo apt-get install -y ansible git
```

## 2. Download the repository
```bash
git clone https://github.com/Mohsin00sudo/DevOps_lab.git
```

## 3. Install the Ansible collection
```bash
cd ~/DevOps_lab/ansible
ansible-galaxy collection install -r requirements.yml
```

## 4. Deploy the stack (10 to 15 minutes)
```bash
ansible-playbook setup_ec2.yml
```

Then open http://13.239.96.173/ in the browser.

## 5. Reconnect, then run the monitoring playbook twice
Close the terminal, connect again (Connect -> EC2 Instance Connect), then:
```bash
cd ~/DevOps_lab/ansible
ansible-playbook install_monitoring.yml
```
```bash
ansible-playbook install_monitoring.yml
```
The second run must show `changed=0` for every host.

## 6. Checks for screenshots
```bash
cd /opt/devops_lab && docker compose ps
```
```bash
curl -s localhost/api/health
```
```bash
curl -s -X POST localhost/api/predict -H 'Content-Type: application/json' --data-binary @/opt/devops_lab/backend/test_payload.json
```
```bash
curl -s 'localhost/api/history?limit=5'
```

## All of steps 1 to 4 in one paste
```bash
sudo apt-get update && sudo apt-get install -y ansible git && git clone https://github.com/Mohsin00sudo/DevOps_lab.git && cd ~/DevOps_lab/ansible && ansible-galaxy collection install -r requirements.yml && ansible-playbook setup_ec2.yml
```

---

# While the build runs

## Overleaf paper (Step 8)
1. Open https://github.com/Mohsin00sudo/DevOps_lab/tree/main/paper
2. Download `main.tex` and `references.bib` (open each file, then the download button at the top right).
   - Direct links: https://github.com/Mohsin00sudo/DevOps_lab/blob/main/paper/main.tex and https://github.com/Mohsin00sudo/DevOps_lab/blob/main/paper/references.bib
3. Open https://www.overleaf.com -> New Project -> Blank Project -> name `IDS Capstone Paper`.
4. Delete the default `main.tex`, then upload both downloaded files.
5. Press **Recompile** (IEEE format).
6. The university name (Air University, E-9 Campus, Islamabad) is already filled in. Press **Recompile** -> **Download PDF**.

## Protect the main branch (2 minutes)
Open https://github.com/Mohsin00sudo/DevOps_lab/settings/branches
1. **Add branch ruleset** (or **Add rule**), branch name pattern: `main`
2. Tick **Require a pull request before merging**
3. Tick **Require status checks to pass** and add:
   - `ML service (Python, model quality gate)`
   - `PHP API gateway`
   - `Angular build and unit tests`
   - `Compose stack end-to-end`
4. **Create** / **Save**

---

# Website not opening? Run these on EC2
```bash
sudo docker ps --format 'table {{.Names}}\t{{.Status}}\t{{.Ports}}'
```
```bash
grep FRONTEND_PORT /opt/devops_lab/.env
```
```bash
curl -s -o /dev/null -w 'local HTTP %{http_code}\n' http://localhost/ ; curl -s localhost/api/health | head -c 300; echo
```
If the containers are missing, start them:
```bash
cd /opt/devops_lab && sudo docker compose up --build -d --wait && sudo docker compose ps
```
If `local HTTP 200` works but the browser does not: open port 80 in the security group
(EC2 -> Instances -> ids-capstone -> Security tab -> security group -> Edit inbound rules ->
Add rule -> Type HTTP, Source Anywhere-IPv4 -> Save rules), and type `http://13.239.96.173/` (not https).
