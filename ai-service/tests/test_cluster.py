"""The numpy clustering maths, checked against scikit-learn (a dev-only dependency)."""

from __future__ import annotations

import warnings
from typing import Any

import numpy as np
import pytest
from sklearn.cluster import HDBSCAN, KMeans
from sklearn.metrics import adjusted_rand_score
from sklearn.metrics import silhouette_score as sk_silhouette

from app.pipeline.cluster import hdbscan, kmeans, pairwise_distances, silhouette_score


def blobs(seed: int, n: int, centres: int, dim: int = 384, spread: float = 0.35) -> Any:
    """Unit vectors around a few random directions, like source embeddings."""
    rng = np.random.default_rng(seed)
    middles = rng.normal(size=(centres, dim))
    owners = rng.integers(centres, size=n)
    x = middles[owners] + spread * rng.normal(size=(n, dim)) * np.sqrt(dim) / 10
    return x / np.linalg.norm(x, axis=1, keepdims=True)


def same_partition(a: Any, b: Any) -> bool:
    """Equal up to renaming the labels (noise -1 must match exactly)."""
    if not np.array_equal(a == -1, b == -1):
        return False
    pairs = set(zip(a.tolist(), b.tolist(), strict=True))
    return len(pairs) == len({p[0] for p in pairs}) == len({p[1] for p in pairs})


def sk_hdbscan(x: Any) -> Any:
    with warnings.catch_warnings():
        warnings.simplefilter("ignore", FutureWarning)
        return HDBSCAN(min_cluster_size=2, copy=True).fit_predict(x)


def test_pairwise_distances() -> None:
    x = np.array([[0.0, 0.0], [3.0, 4.0], [0.0, 1.0]])
    expected = np.array([[0, 5, 1], [5, 0, np.sqrt(18)], [1, np.sqrt(18), 0]])
    assert np.allclose(pairwise_distances(x), expected)


@pytest.mark.parametrize("seed", range(40))
def test_silhouette_matches_sklearn(seed: int) -> None:
    rng = np.random.default_rng(seed)
    n = int(rng.integers(3, 31))
    x = blobs(seed, n, centres=3)
    k = int(rng.integers(2, n))
    labels = rng.integers(k, size=n)
    labels[:k] = np.arange(k)  # every label used at least once
    assert silhouette_score(x, labels) == pytest.approx(sk_silhouette(x, labels), abs=1e-9)


def test_silhouette_singleton_scores_zero() -> None:
    x = np.array([[0.0], [0.1], [5.0]])
    labels = np.array([0, 0, 1])
    assert silhouette_score(x, labels) == pytest.approx(sk_silhouette(x, labels))


@pytest.mark.parametrize("labels", [[0, 0, 0], [0, 1, 2]])
def test_silhouette_rejects_bad_cluster_counts(labels: list[int]) -> None:
    with pytest.raises(ValueError, match="between 2 and n - 1"):
        silhouette_score(np.eye(3), np.array(labels))


@pytest.mark.parametrize("seed", range(30))
def test_kmeans_as_good_as_sklearn(seed: int) -> None:
    rng = np.random.default_rng(seed)
    n = int(rng.integers(6, 31))
    k = int(rng.integers(2, 7))
    x = blobs(seed, n, centres=k)
    labels, inertia = kmeans(x, k)
    reference = KMeans(k, n_init=10, random_state=seed).fit(x)
    assert len(np.unique(labels)) == k
    assert inertia <= reference.inertia_ * 1.02 + 1e-9
    # well-separated blobs: the same grouping
    if reference.inertia_ < 0.5 * n:
        assert adjusted_rand_score(labels, reference.labels_) > 0.9


def test_kmeans_is_deterministic_and_checks_k() -> None:
    x = blobs(1, 12, centres=3)
    assert np.array_equal(kmeans(x, 3)[0], kmeans(x, 3)[0])
    with pytest.raises(ValueError):
        kmeans(x, 13)
    with pytest.raises(ValueError):
        kmeans(x, 0)


def test_kmeans_handles_duplicate_points() -> None:
    x = np.array([[1.0, 0.0]] * 4 + [[0.0, 1.0]] * 2)
    labels, inertia = kmeans(x, 3)
    assert inertia == pytest.approx(0.0)
    assert len(set(labels[:4].tolist())) >= 1


@pytest.mark.parametrize("seed", range(120))
def test_hdbscan_matches_sklearn(seed: int) -> None:
    rng = np.random.default_rng(seed)
    n = int(rng.integers(2, 31))
    centres = int(rng.integers(1, 7))
    spread = float(rng.choice([0.1, 0.3, 0.6, 1.5]))
    x = blobs(seed, n, centres=centres, spread=spread)
    ours, theirs = hdbscan(x), sk_hdbscan(x)
    assert same_partition(ours, theirs), (ours.tolist(), theirs.tolist())


@pytest.mark.parametrize("seed", range(40))
def test_hdbscan_matches_sklearn_in_low_dimensions(seed: int) -> None:
    rng = np.random.default_rng(1000 + seed)
    n = int(rng.integers(2, 31))
    x = rng.normal(size=(n, 2)) + rng.integers(4, size=(n, 1)) * 3.0
    assert same_partition(hdbscan(x), sk_hdbscan(x))


def test_hdbscan_tiny_inputs() -> None:
    assert hdbscan(np.zeros((1, 3))).tolist() == [-1]
    two = np.array([[0.0, 0.0], [1.0, 0.0]])
    assert same_partition(hdbscan(two), sk_hdbscan(two))


def test_hdbscan_two_clear_groups() -> None:
    x = np.array([[0, 0], [0, 0.1], [0.1, 0], [10, 10], [10, 10.1], [10.1, 10]])
    labels = hdbscan(x)
    assert labels[0] == labels[1] == labels[2] != labels[3] == labels[4] == labels[5]
    assert -1 not in labels
