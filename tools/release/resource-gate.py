"""Compare validated cache workloads against an installed reference on Linux."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import math
from pathlib import Path
import statistics
import subprocess

import runwire_http_resource


RESOURCE_METRICS = (
    "cpu_us_per_request",
    "p50_us",
    "p95_us",
    "p99_us",
    "peak_heap",
    "peak_rss_kib",
)
MAX_CONTROL_VARIATION = 2.5
MAX_THROUGHPUT_REGRESSION = 2.0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("backend", choices=(
        "memory", "apcu", "file", "php-files", "sqlite", "redis", "valkey", "memcached", "node", "runwire-http",
    ))
    parser.add_argument("--reference", required=True, type=Path, help="Reference vendor/autoload.php")
    parser.add_argument("--candidate", required=True, type=Path, help="Candidate vendor/autoload.php")
    parser.add_argument("--cpus", required=True, nargs="+", type=int, help="Linux CPUs for the PHP workers")
    parser.add_argument("--seconds", type=int, default=10, help="Measured seconds per sample")
    parser.add_argument("--workers", type=int, default=2, help="Runwire HTTP worker count")
    parser.add_argument("--clients", type=int, default=8, help="Concurrent Runwire HTTP connections")
    parser.add_argument("--redis-port", type=int, default=6379, help="Isolated loopback Redis port for Runwire HTTP")
    parser.add_argument("--output", required=True, type=Path, help="Where to write the JSON result")
    for metric in RESOURCE_METRICS:
        parser.add_argument("--max-" + metric.replace("_", "-"), type=float, help="Optional absolute per-worker budget")
    args = parser.parse_args()
    if args.seconds < 1 or len(set(args.cpus)) != len(args.cpus) or min(args.cpus) < 0:
        parser.error("Use a positive duration and distinct nonnegative CPU numbers.")
    if not args.reference.is_file() or not args.candidate.is_file():
        parser.error("Both autoload paths must refer to installed consumers.")
    if args.backend == "runwire-http" and not (1 <= args.workers <= 16 and args.workers <= args.clients <= 128
                                               and 1 <= args.redis_port <= 65535):
        parser.error("Use 1 to 16 Runwire workers, workers to 128 clients, and a valid Redis port.")
    budgets = {metric: getattr(args, "max_" + metric) for metric in RESOURCE_METRICS}
    if any(value is not None and (not math.isfinite(value) or value <= 0) for value in budgets.values()):
        parser.error("Resource budgets must be positive and finite.")

    lanes = (
        ("reference", args.reference.resolve()),
        ("control", args.reference.resolve()),
        ("candidate", args.candidate.resolve()),
    )
    samples = {lane: [] for lane, _ in lanes}
    worker = Path(__file__).with_name("resource-workload.php")
    with ThreadPoolExecutor(max_workers=len(args.cpus)) as workers:
        for rotation in range(len(lanes)):
            for lane, autoload in lanes[rotation:] + lanes[:rotation]:
                if args.backend == "runwire-http":
                    result = runwire_http_resource.sample(
                        autoload, args.seconds, args.cpus, args.workers, args.clients, args.redis_port,
                    )
                    samples[lane].append([result])
                    continue
                jobs = [
                    workers.submit(sample, worker, autoload, args.backend, args.seconds, cpu)
                    for cpu in args.cpus
                ]
                samples[lane].append([job.result() for job in jobs])

    medians = {lane: summarize(runs) for lane, runs in samples.items()}
    reference_rpm = medians["reference"]["aggregate_rpm"]
    control_change = 100 * (medians["control"]["aggregate_rpm"] / reference_rpm - 1)
    candidate_change = 100 * (medians["candidate"]["aggregate_rpm"] / reference_rpm - 1)
    budget_failures = [
        metric for metric, limit in budgets.items()
        if limit is not None
        and any(
            worker_result[metric] > limit
            for run in samples["candidate"] for worker_result in run
        )
    ]
    if budget_failures:
        decision = "regression"
    elif abs(control_change) > MAX_CONTROL_VARIATION:
        decision = "inconclusive"
    elif candidate_change < -MAX_THROUGHPUT_REGRESSION:
        decision = "regression"
    else:
        decision = "passed"

    summary = {
        "backend": args.backend,
        "cpus": args.cpus,
        "seconds": args.seconds,
        "control_change_percent": control_change,
        "candidate_change_percent": candidate_change,
        "resource_budget_failures": budget_failures,
        "decision": decision,
        "medians": medians,
    }
    if args.backend == "runwire-http":
        summary.update(workers=args.workers, clients=args.clients)
    args.output.write_text(json.dumps({"summary": summary, "samples": samples}, indent=2) + "\n")
    print(json.dumps(summary))
    return 0 if decision == "passed" else 1


def sample(worker, autoload, backend, seconds, cpu):
    command = (
        "taskset", "-c", str(cpu), "php",
        "-d", "opcache.enable_cli=1",
        "-d", "apc.enable_cli=1",
        "-d", "error_reporting=E_ALL",
        "-d", "zend.exception_ignore_args=1",
        "-d", f"auto_prepend_file={autoload}",
        str(worker), backend, str(seconds),
    )
    return json.loads(subprocess.check_output(command, text=True))


def summarize(runs):
    medians = {"aggregate_rpm": statistics.median(sum(worker["rpm"] for worker in run) for run in runs)}
    extra_metrics = (
        "ready_ms", "backend_connections", "backend_commands_per_request",
        "backend_bytes_per_request", "backend_cpu_us_per_request",
    ) if "ready_ms" in runs[0][0] else ()
    for metric in (*RESOURCE_METRICS, *extra_metrics):
        medians[metric] = statistics.median(worker[metric] for run in runs for worker in run)
    return medians


if __name__ == "__main__":
    raise SystemExit(main())
