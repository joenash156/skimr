"""Theme clustering maths (spec 6.3 "Cluster", brief B3), in numpy only.

Spec 8 names scikit-learn for HDBSCAN, KMeans and the silhouette score, but importing it
adds about 90 MB to the service (424 -> 514 MB), past Render's 512 MB limit. A project
has at most 30 sources, so these are small numpy versions instead. They follow
scikit-learn's algorithms and defaults, and the tests check them against scikit-learn
(a dev-only dependency) on many random datasets.

All functions take an (n, d) float matrix and return integer labels, -1 for noise.
"""

from __future__ import annotations

from typing import Any

import numpy as np

Matrix = np.ndarray[Any, np.dtype[np.float64]]
Labels = np.ndarray[Any, np.dtype[np.int64]]

KMEANS_RUNS = 10
KMEANS_MAX_ITER = 300
KMEANS_TOL = 1e-4


def pairwise_distances(x: Matrix) -> Matrix:
    """Euclidean distance between every pair of rows."""
    squared = np.sum(x * x, axis=1)
    d2 = squared[:, None] + squared[None, :] - 2.0 * (x @ x.T)
    np.fill_diagonal(d2, 0.0)
    result: Matrix = np.sqrt(np.maximum(d2, 0.0))
    return result


# ---------------------------------------------------------------- silhouette


def silhouette_score(x: Matrix, labels: Labels) -> float:
    """Mean silhouette coefficient (as ``sklearn.metrics.silhouette_score``, euclidean).

    A point alone in its cluster scores 0. Needs 2 <= number of clusters <= n - 1.
    """
    names = np.unique(labels)
    n = len(labels)
    if not 2 <= len(names) <= n - 1:
        raise ValueError("silhouette needs between 2 and n - 1 clusters")
    distances = pairwise_distances(x)
    members = [labels == name for name in names]
    sizes = np.array([m.sum() for m in members])
    # sums[i, c]: total distance from point i to the points of cluster c
    sums = np.stack([distances[:, m].sum(axis=1) for m in members], axis=1)
    own = np.searchsorted(names, labels)
    own_size = sizes[own]
    a = sums[np.arange(n), own] / np.maximum(own_size - 1, 1)
    means = sums / sizes[None, :]
    means[np.arange(n), own] = np.inf
    b = means.min(axis=1)
    with np.errstate(invalid="ignore", divide="ignore"):
        s = (b - a) / np.maximum(a, b)
    s = np.where(own_size > 1, np.nan_to_num(s), 0.0)
    return float(s.mean())


# ---------------------------------------------------------------- k-means


def _kmeans_plus_plus(x: Matrix, k: int, rng: np.random.Generator) -> Matrix:
    """Greedy k-means++ seeding, as scikit-learn does it (2 + log k trials per centre)."""
    n = x.shape[0]
    trials = 2 + int(np.log(k))
    centres = np.empty((k, x.shape[1]))
    centres[0] = x[rng.integers(n)]
    closest = np.sum((x - centres[0]) ** 2, axis=1)
    for c in range(1, k):
        total = closest.sum()
        if total <= 0:
            centres[c:] = x[rng.integers(n, size=k - c)]
            break
        candidates = np.searchsorted(np.cumsum(closest), rng.random(trials) * total)
        candidates = np.minimum(candidates, n - 1)
        d = np.sum((x[None, :, :] - x[candidates][:, None, :]) ** 2, axis=2)
        options = np.minimum(closest[None, :], d)
        best = int(np.argmin(options.sum(axis=1)))
        centres[c] = x[candidates[best]]
        closest = options[best]
    return centres


def _lloyd(x: Matrix, centres: Matrix) -> tuple[Labels, float]:
    for _ in range(KMEANS_MAX_ITER):
        d = np.sum((x[:, None, :] - centres[None, :, :]) ** 2, axis=2)
        labels: Labels = np.argmin(d, axis=1).astype(np.int64)
        moved = centres.copy()
        for c in range(len(centres)):
            mine = labels == c
            if mine.any():
                moved[c] = x[mine].mean(axis=0)
            else:  # an empty cluster takes the point farthest from its centre
                far = int(np.argmax(d[np.arange(len(x)), labels]))
                moved[c] = x[far]
        shift = float(np.sum((moved - centres) ** 2))
        centres = moved
        if shift <= KMEANS_TOL * float(np.mean(np.var(x, axis=0))):
            break
    d = np.sum((x[:, None, :] - centres[None, :, :]) ** 2, axis=2)
    labels = np.argmin(d, axis=1).astype(np.int64)
    inertia = float(d[np.arange(len(x)), labels].sum())
    return labels, inertia


def kmeans(x: Matrix, k: int, seed: int = 0) -> tuple[Labels, float]:
    """Best of ``KMEANS_RUNS`` k-means++ runs: (labels, inertia). Deterministic per seed."""
    if not 1 <= k <= len(x):
        raise ValueError("k must be between 1 and the number of points")
    rng = np.random.default_rng(seed)
    best = _lloyd(x, _kmeans_plus_plus(x, k, rng))
    for _ in range(KMEANS_RUNS - 1):
        labels, inertia = _lloyd(x, _kmeans_plus_plus(x, k, rng))
        if inertia < best[1]:
            best = (labels, inertia)
    return best


# ---------------------------------------------------------------- HDBSCAN


def _minimum_spanning_tree(weights: Matrix) -> list[tuple[int, int, float]]:
    """Prim's algorithm on a dense symmetric matrix: edges (a, b, weight)."""
    n = len(weights)
    in_tree = np.zeros(n, dtype=bool)
    best = np.full(n, np.inf)
    parent = np.zeros(n, dtype=np.int64)
    current = 0
    edges: list[tuple[int, int, float]] = []
    for _ in range(n - 1):
        in_tree[current] = True
        closer = (~in_tree) & (weights[current] < best)
        best[closer] = weights[current][closer]
        parent[closer] = current
        candidates = np.where(in_tree, np.inf, best)
        nxt = int(np.argmin(candidates))
        edges.append((int(parent[nxt]), nxt, float(best[nxt])))
        current = nxt
    return edges


def _single_linkage(
    n: int, edges: list[tuple[int, int, float]]
) -> list[tuple[int, int, float, int]]:
    """Merge rows (left, right, distance, size); merged node i gets id n + i."""
    order = sorted(range(len(edges)), key=lambda i: edges[i][2])
    root = list(range(2 * n - 1))
    size = [1] * n + [0] * (n - 1)

    def find(node: int) -> int:
        while root[node] != node:
            root[node] = root[root[node]]
            node = root[node]
        return node

    rows: list[tuple[int, int, float, int]] = []
    for i, edge in enumerate(order):
        a, b, distance = edges[edge]
        left, right = find(a), find(b)
        new = n + i
        root[left] = root[right] = new
        size[new] = size[left] + size[right]
        rows.append((left, right, distance, size[new]))
    return rows


def _condense(
    n: int, rows: list[tuple[int, int, float, int]], min_size: int
) -> list[tuple[int, int, float, int]]:
    """Condensed tree rows (parent, child, lambda, child_size). Clusters are numbered from n."""

    def children(node: int) -> tuple[int, int]:
        left, right, _, _ = rows[node - n]
        return left, right

    def count(node: int) -> int:
        return rows[node - n][3] if node >= n else 1

    def descendants(node: int) -> list[int]:
        out, todo = [], [node]
        while todo:
            current = todo.pop()
            out.append(current)
            if current >= n:
                todo.extend(children(current))
        return out

    top = 2 * n - 2
    relabel = {top: n}
    next_label = n + 1
    ignore: set[int] = set()
    result: list[tuple[int, int, float, int]] = []
    queue = [top]
    while queue:
        node = queue.pop(0)
        if node in ignore or node < n:
            continue
        left, right = children(node)
        distance = rows[node - n][2]
        lam = 1.0 / distance if distance > 0 else np.inf
        left_n, right_n = count(left), count(right)
        queue.extend((left, right))
        if left_n >= min_size and right_n >= min_size:
            for child, child_n in ((left, left_n), (right, right_n)):
                relabel[child] = next_label
                next_label += 1
                result.append((relabel[node], relabel[child], lam, child_n))
        else:
            for child, child_n in ((left, left_n), (right, right_n)):
                if child_n >= min_size:
                    relabel[child] = relabel[node]  # the cluster carries on as this child
                    continue
                for sub in descendants(child):
                    if sub < n:
                        result.append((relabel[node], sub, lam, 1))
                    ignore.add(sub)
    return result


def _select_clusters(tree: list[tuple[int, int, float, int]], root: int) -> set[int]:
    """Excess-of-mass selection, without the root (scikit-learn's default)."""
    births: dict[int, float] = {root: 0.0}
    for _, child, lam, size in tree:
        if size > 1:
            births[child] = lam
    stability = dict.fromkeys(births, 0.0)
    for parent, _, lam, size in tree:
        stability[parent] += (lam - births[parent]) * size
    cluster_children: dict[int, list[int]] = {c: [] for c in births}
    for parent, child, _, size in tree:
        if size > 1:
            cluster_children[parent].append(child)

    selected = {c: True for c in births if c != root}
    for node in sorted(selected, reverse=True):
        below = sum(stability[c] for c in cluster_children[node])
        if below > stability[node]:
            selected[node] = False
            stability[node] = below
        else:
            todo = list(cluster_children[node])
            while todo:
                sub = todo.pop()
                selected[sub] = False
                todo.extend(cluster_children[sub])
    return {c for c, keep in selected.items() if keep}


def hdbscan(x: Matrix, min_cluster_size: int = 2) -> Labels:
    """Labels as ``sklearn.cluster.HDBSCAN(min_cluster_size)`` gives them, up to renaming.

    Defaults match scikit-learn: euclidean, ``min_samples = min_cluster_size``,
    excess-of-mass selection, no single cluster, no epsilon.
    """
    n = len(x)
    labels: Labels = np.full(n, -1, dtype=np.int64)
    if n < 2:
        return labels
    distances = pairwise_distances(x)
    k = min(min_cluster_size, n) - 1  # the point itself counts as its first neighbour
    core = np.sort(distances, axis=1)[:, k]
    reach = np.maximum(distances, np.maximum(core[:, None], core[None, :]))
    rows = _single_linkage(n, _minimum_spanning_tree(reach))
    tree = _condense(n, rows, min_cluster_size)
    chosen = _select_clusters(tree, root=n)

    parent_of = {child: parent for parent, child, _, _ in tree}
    names = {cluster: i for i, cluster in enumerate(sorted(chosen))}
    for point in range(n):
        node = parent_of.get(point)
        while node is not None and node not in chosen:
            node = parent_of.get(node)
        if node is not None:
            labels[point] = names[node]
    return labels
