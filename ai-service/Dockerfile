# Skimr AI service. Runs on Render (Docker runtime, root directory ai-service).
# Secrets are NOT baked in: Render injects them as environment variables.
FROM python:3.11-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PORT=8000 \
    FASTEMBED_CACHE_PATH=/srv/models

# Tesseract is a program, not a Python package (spec 8). eng ships with tesseract-ocr.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        tesseract-ocr tesseract-ocr-fra tesseract-ocr-spa \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /srv

# Run as an unprivileged user (created early so it can own the model cache).
RUN useradd --system --uid 10001 --no-create-home skimr

# Dependencies first, so code changes don't reinstall them.
COPY requirements.txt .
RUN pip install -r requirements.txt

# The embedding model (about 220 MB) is baked into the image, so Render never downloads
# it at startup. Must match MODEL_NAME in app/pipeline/embed.py (a test checks this).
ARG EMBED_MODEL=sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2
RUN python -c "from fastembed import TextEmbedding; TextEmbedding('${EMBED_MODEL}')" \
    && chown -R skimr /srv/models
# From here on the model is only read from the cache, never fetched.
ENV HF_HUB_OFFLINE=1

COPY app ./app

USER skimr

EXPOSE 8000

# Shell form so Render's $PORT is expanded; exec so uvicorn receives stop signals.
CMD ["sh", "-c", "exec uvicorn app.main:app --host 0.0.0.0 --port \"$PORT\""]
