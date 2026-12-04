# Skimr AI service. Runs on Render (Docker runtime, root directory ai-service).
# Secrets are NOT baked in: Render injects them as environment variables.

# ---- Stage 1: download the embedding model, trim it to Latin/Greek tokens and check
# it gives the same vectors (app/tools/trim_model.py). Only its output is kept.
FROM python:3.11-slim AS model
ENV PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1 PYTHONDONTWRITEBYTECODE=1
WORKDIR /build
COPY requirements.txt requirements-model.txt ./
RUN pip install -r requirements-model.txt
COPY app/tools/trim_model.py ./trim_model.py
RUN python trim_model.py --out /model --check

# ---- Stage 2: the service.
FROM python:3.11-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PORT=8000 \
    EMBED_MODEL_PATH=/srv/model \
    HF_HUB_OFFLINE=1 \
    # glibc: fewer per-thread arenas, and hand freed memory back to the OS (512 MB limit).
    MALLOC_ARENA_MAX=2 \
    MALLOC_TRIM_THRESHOLD_=131072 \
    MALLOC_MMAP_THRESHOLD_=131072 \
    # Tesseract: one thread (less memory, and Render gives us a fraction of one CPU).
    OMP_THREAD_LIMIT=1

# Tesseract is a program, not a Python package (spec 8). eng ships with tesseract-ocr.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        tesseract-ocr tesseract-ocr-fra tesseract-ocr-spa \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /srv

# Run as an unprivileged user.
RUN useradd --system --uid 10001 --no-create-home skimr

# Dependencies first, so code changes don't reinstall them.
COPY requirements.txt .
RUN pip install -r requirements.txt

# The trimmed embedding model (about 140 MB) is baked in, so Render never downloads it
# and it fits in 512 MB. Read-only: nothing writes to it at run time.
COPY --from=model /model /srv/model

COPY app ./app

USER skimr

EXPOSE 8000

# Shell form so Render's $PORT is expanded; exec so uvicorn receives stop signals.
CMD ["sh", "-c", "exec uvicorn app.main:app --host 0.0.0.0 --port \"$PORT\""]
