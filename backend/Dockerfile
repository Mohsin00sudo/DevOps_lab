# ML service: Flask API + trained hybrid model (internal only, reached through the PHP gateway)
FROM python:3.12-slim
WORKDIR /app
# Requirements first: this 400 MB layer stays cached when only the code changes.
COPY requirements.txt .
RUN pip install --no-cache-dir --default-timeout=180 --retries 10 -r requirements.txt
COPY . .
EXPOSE 5000
HEALTHCHECK --interval=10s --timeout=5s --retries=5 \
  CMD python -c "import urllib.request; urllib.request.urlopen('http://localhost:5000/health', timeout=4)"
# 0.0.0.0 so other containers on the Compose network can reach it
CMD ["flask", "--app", "app", "run", "--host", "0.0.0.0", "--port", "5000"]
