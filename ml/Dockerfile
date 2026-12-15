# Crop Guard vision service: CPU-only ONNX inference, no PyTorch at runtime.
FROM python:3.12-slim
WORKDIR /srv
COPY serve/requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt && useradd --system --uid 10001 vision
COPY serve/app.py serve/app.py
COPY models/cropguard-v1.onnx models/cropguard-v1.json models/
ENV MODEL_PATH=/srv/models/cropguard-v1
USER vision
EXPOSE 8100
HEALTHCHECK --interval=30s --timeout=5s --retries=3 CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8100/health', timeout=4)"
CMD ["uvicorn", "serve.app:app", "--host", "0.0.0.0", "--port", "8100", "--workers", "1"]
