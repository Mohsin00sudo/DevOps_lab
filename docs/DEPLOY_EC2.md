# Deploying the IDS stack on AWS EC2

This guide puts the three-container stack (Angular + nginx, PHP gateway, Flask ML service) on a public Ubuntu EC2 instance. Ansible does the server setup, so the manual part is only creating the instance and running four commands.

```
Internet --:80--> EC2 security group --> ids-frontend (nginx) --> ids-php-api --> ids-ml-service
                                         (only port 80 is public; 5000 and the PHP port stay private)
```

## 1. Create the instance (AWS Console)

1. Open **EC2 → Instances → Launch instances**.
2. **Name:** `ids-capstone`.
3. **AMI:** Ubuntu Server 24.04 LTS or newer (64-bit x86). The reference deployment ran on Ubuntu 26.04 LTS.
4. **Instance type:** `t3.small` is recommended. `t2.micro` / `t3.micro` (free tier) also works because the playbook adds 2 GB of swap, but the first build is slower.
5. **Key pair:** create a new key pair, type RSA, format `.pem`, named `ids-key`. Download it and keep it safe; never commit it to Git.
6. **Network settings → Edit → Security group** named `ids-sg` with these inbound rules:

   | Type | Port | Source | Why |
   |---|---|---|---|
   | SSH | 22 | My IP | Administration only |
   | HTTP | 80 | Anywhere (0.0.0.0/0) | Public web app |

   Do **not** open 5000 or any PHP port: those services are reached only through nginx.

   Common mistake: choosing **HTTPS (443)** instead of **HTTP (80)**. The app is served on port 80, so with only 443 open the page never loads even though the containers are healthy. Fix: security group → **Edit inbound rules** → **Add rule** → Type **HTTP**, Source **Anywhere-IPv4** → **Save rules**.
7. **Storage:** 20 GiB gp3 (the three images and the build cache need more than the default 8 GiB).
8. Click **Launch instance**, then copy its **Public IPv4 address** (for example `203.0.113.10`).

## 2. Connect with SSH

Windows PowerShell (from the folder that holds the key):

```powershell
ssh -i ids-key.pem ubuntu@203.0.113.10
```

If Windows complains that the key file is too open, run once:

```powershell
icacls ids-key.pem /inheritance:r /grant:r "$($env:USERNAME):(R)"
```

You can also use **EC2 → Connect → EC2 Instance Connect** in the browser.

## 3. Install Ansible and deploy (on the instance)

```bash
sudo apt-get update && sudo apt-get install -y ansible git
git clone https://github.com/Mohsin00sudo/DevOps_lab.git
cd DevOps_lab/ansible
ansible-galaxy collection install -r requirements.yml
ansible-playbook setup_ec2.yml
```

`setup_ec2.yml` installs Docker and the Compose plugin, adds swap, clones the repository to `/opt/devops_lab`, sets `FRONTEND_PORT=80` in `.env`, builds the three images and waits until every health check passes. The first run takes about 5 to 15 minutes, depending on the instance type.

Open `http://<Public IPv4 address>/` in a browser, click **Load sample record**, then **Run local prediction**. The result panel shows the PHP gateway request id and latency.

## 4. Configure the running containers with Ansible

The setup playbook added `ubuntu` to the `docker` group. Group membership starts with a new login, so first run `exit` and SSH in again (or run `newgrp docker`). Then:

```bash
cd ~/DevOps_lab/ansible
ansible-playbook install_monitoring.yml      # installs htop, curl, ps in each container
ansible-playbook install_monitoring.yml      # second run: every host reports changed=0
```

The second run proves the playbook is idempotent. Screenshot the `PLAY RECAP` of both runs for the report.

## 5. Useful checks on the instance

```bash
cd /opt/devops_lab
sudo docker compose ps                              # three containers, all healthy
curl -s localhost/api/health                        # gateway + ML service status
curl -s -X POST localhost/api/predict -H 'Content-Type: application/json' \
     --data-binary @backend/test_payload.json        # prediction through nginx and PHP
curl -s 'localhost/api/history?limit=5'             # predictions logged by PHP in SQLite
sudo docker exec -it ids-php-api htop               # live monitoring inside a container
```

## 6. Updating after a new push

```bash
cd ~/DevOps_lab/ansible && git pull && ansible-playbook setup_ec2.yml
```

## 7. Stopping costs

Stop the instance (**Instance state → Stop**) when you are not presenting. Terminate it after grading. A stopped instance usually gets a new public IP when it starts again; allocate an **Elastic IP** if the address must stay fixed.

## Reference deployment (18 December 2026)

| Item | Value |
|---|---|
| Region | ap-southeast-2 (Sydney) |
| Instance type | t3.small |
| OS | Ubuntu 26.04 LTS |
| Storage | 20 GiB |
| Public inbound ports | 80 (HTTP), 22 (SSH) |
| Deployed with | `ansible-playbook setup_ec2.yml` |

The public IP changes when the instance is stopped and started, so it is not recorded here.

## Evidence to collect for the report

- EC2 instance summary page (type, AMI, public IP) and the `ids-sg` inbound rules
- Browser showing a prediction at the public IP
- `docker compose ps` with three healthy containers
- Both `install_monitoring.yml` recaps (the second with `changed=0`)
