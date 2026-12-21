#!/usr/bin/env python3
"""DIAGNOSTIC, NOT FOR MERGE. How long this machine's disk takes to sync a
4 KiB write, 400 times, in the directory given."""
import os
import sys
import time

f = os.open(os.path.join(sys.argv[1], "fsync-probe"), os.O_WRONLY | os.O_CREAT, 0o600)
took = []
for i in range(400):
    os.pwrite(f, os.urandom(4096), 4096 * (i % 64))
    start = time.perf_counter()
    os.fsync(f)
    took.append((time.perf_counter() - start) * 1000)
    time.sleep(0.005)
took.sort()
print("fsync of 4 KiB, ms: median %.2f p90 %.2f p99 %.2f max %.2f; over 20 ms: %d, over 100 ms: %d of %d" % (
    took[200], took[360], took[396], took[-1], sum(t > 20 for t in took), sum(t > 100 for t in took), len(took)))
