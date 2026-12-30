"""Exercise a native Runwire supervisor from an isolated production install."""

from concurrent.futures import ThreadPoolExecutor
from http.client import HTTPConnection
import os
from pathlib import Path
import signal
import socket
import subprocess
from tempfile import TemporaryFile
import time


def sample(autoload, seconds, cpus, workers, clients, redis_port):
    with socket.socket() as address:
        address.bind(("127.0.0.1", 0))
        port = address.getsockname()[1]

    command = (
        "taskset", "-c", ",".join(map(str, cpus)), "php",
        "-d", "opcache.enable_cli=1",
        "-d", "zend.exception_ignore_args=1",
        "-d", f"auto_prepend_file={autoload}",
        str(Path(__file__).with_name("runwire-consumer") / "http-resource.php"),
        str(port), str(redis_port), str(workers),
    )
    with TemporaryFile() as log:
        started = time.monotonic()
        with subprocess.Popen(command, stdout=log, stderr=log, start_new_session=True) as process:
            try:
                wait_for_ready(process, port, started + 10)
                ready_ms = (time.monotonic() - started) * 1000
                children = worker_pids(process.pid)
                if len(children) != workers:
                    raise RuntimeError(f"Expected {workers} Runwire workers, found {len(children)}")
                warmup_end = time.monotonic() + 3
                stop = warmup_end + seconds
                with ThreadPoolExecutor(max_workers=clients) as pool:
                    active = [
                        pool.submit(drive, port, index, clients, warmup_end, stop)
                        for index in range(clients)
                    ]
                    time.sleep(max(0, warmup_end - time.monotonic()))
                    cpu_start = cpu_ticks([process.pid, *children])
                    backend_start = redis_counters(redis_port)
                    time.sleep(max(0, stop - time.monotonic()))
                    cpu_end = cpu_ticks([process.pid, *children])
                    backend_end = redis_counters(redis_port)
                    reports = [result.result() for result in active]
                if worker_pids(process.pid) != children:
                    raise RuntimeError("The supervisor replaced a worker during the measurement")
                result = summarize(reports, workers, children, seconds, ready_ms, cpu_end - cpu_start)
                for field in backend_start:
                    result[field] = (backend_end[field] - backend_start[field]) / result["requests"]
                return result
            except (RuntimeError, OSError, ValueError) as failure:
                log.seek(0)
                raise RuntimeError(f"{failure}\n{log.read().decode(errors='replace')}") from failure
            finally:
                if process.poll() is None:
                    process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    os.killpg(process.pid, signal.SIGKILL)
                    process.wait()


def wait_for_ready(process, port, deadline):
    while process.poll() is None and time.monotonic() < deadline:
        connection = HTTPConnection("127.0.0.1", port, timeout=1)
        try:
            if get(connection, "/ready") == b"ready":
                return
        except ConnectionError:
            pass
        finally:
            connection.close()
        time.sleep(0.02)
    raise RuntimeError("Runwire did not become ready")


def get(connection, path):
    connection.request("GET", path)
    response = connection.getresponse()
    body = response.read()
    if response.status != 200:
        raise RuntimeError(f"HTTP {response.status} for {path}")
    return body


def drive(port, index, clients, warmup_end, stop):
    connection = HTTPConnection("127.0.0.1", port, timeout=2)
    latencies = []
    sockets = set()
    heap = 0
    count = 0
    try:
        started = time.monotonic()
        while started < stop:
            seen, slot, socket_id, peak = map(int, get(connection, f"/request/{index}").split(b":"))
            ended = time.monotonic()
            if seen != index or slot < 0 or socket_id < 1 or peak < 1:
                raise RuntimeError(f"Unexpected worker response for request {index}")
            if started >= warmup_end and ended <= stop:
                count += 1
                sockets.add((slot, socket_id))
                heap = max(heap, peak)
                latencies.append((ended - started) * 1_000_000)
            index += clients
            started = time.monotonic()
    finally:
        connection.close()
    return count, sockets, heap, latencies


def worker_pids(pid):
    return sorted(map(int, Path(f"/proc/{pid}/task/{pid}/children").read_text().split()))


def redis_counters(port):
    with socket.create_connection(("127.0.0.1", port), timeout=2) as connection:
        connection.sendall(b"*1\r\n$4\r\nINFO\r\n")
        with connection.makefile("rb") as reply:
            header = reply.readline(64)
            if not header.startswith(b"$") or not 0 < (length := int(header[1:])) < 512 * 1024:
                raise RuntimeError("The isolated Redis server did not return INFO counters")
            data = reply.read(length).decode("utf-8")
    fields = dict(line.split(":", 1) for line in data.splitlines() if ":" in line and not line.startswith("#"))
    return {
        "backend_commands_per_request": int(fields["total_commands_processed"]),
        "backend_bytes_per_request": int(fields["total_net_input_bytes"]) + int(fields["total_net_output_bytes"]),
        "backend_cpu_us_per_request": (float(fields["used_cpu_sys"]) + float(fields["used_cpu_user"])) * 1_000_000,
    }


def cpu_ticks(pids):
    total = 0
    for pid in pids:
        fields = Path(f"/proc/{pid}/stat").read_text().rsplit(")", 1)[1].split()
        total += int(fields[11]) + int(fields[12])
    return total


def peak_rss(pid):
    for line in Path(f"/proc/{pid}/status").read_text().splitlines():
        if line.startswith("VmHWM:"):
            return int(line.split()[1])
    raise RuntimeError(f"Linux did not report peak RSS for worker {pid}")


def summarize(reports, workers, children, seconds, ready_ms, ticks):
    count = sum(report[0] for report in reports)
    sockets = set().union(*(report[1] for report in reports))
    if (count < 1 or len(sockets) != workers or len({slot for slot, _ in sockets}) != workers
            or len({socket_id for _, socket_id in sockets}) != workers):
        raise RuntimeError(f"Expected one active Redis socket per worker, observed {sorted(sockets)}")
    timings = sorted(latency for _, _, _, latencies in reports for latency in latencies)
    rss = [peak_rss(pid) for pid in children]
    return {
        "requests": count,
        "rpm": count * 60 / seconds,
        "cpu_us_per_request": ticks * 1_000_000 / os.sysconf("SC_CLK_TCK") / count,
        "p50_us": timings[int((len(timings) - 1) * 0.50)],
        "p95_us": timings[int((len(timings) - 1) * 0.95)],
        "p99_us": timings[int((len(timings) - 1) * 0.99)],
        "peak_heap": max(report[2] for report in reports),
        "peak_rss_kib": max(rss),
        "workers": workers,
        "backend_connections": len(sockets),
        "ready_ms": ready_ms,
    }
