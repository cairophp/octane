#!/usr/bin/env python3
"""DIAGNOSTIC, NOT FOR MERGE. For each timed request of a round (a line
"mode path start first total" of the file given first), the file syncs that
the server made between the request's start and its first byte, from the
strace output given second (strace -f -ttt -T -e trace=fsync,fdatasync)."""
import re
import sys

syncs = []  # (start, seconds)
pending = {}
for line in open(sys.argv[2], errors="replace"):
    m = re.match(r"(\d+)\s+(\d+\.\d+)\s+(.*)", line)
    if not m:
        continue
    tid, at, rest = m.group(1), float(m.group(2)), m.group(3)
    took = re.search(r"<(\d+\.\d+)>\s*$", rest)
    if rest.startswith(("fsync(", "fdatasync(")):
        if "<unfinished" in rest:
            pending[tid] = at
        elif took:
            syncs.append((at, float(took.group(1))))
    elif "resumed>" in rest and tid in pending and took:
        syncs.append((pending.pop(tid), float(took.group(1))))

for line in open(sys.argv[1]):
    mode, path, start, first, total = line.split()
    start, first, total = float(start), float(first), float(total)
    # The start was taken before curl began, so its first byte is a little
    # later than start + first: the pieces are 300 ms apart, so 150 ms of
    # slack takes in nothing of the next one.
    inside = [s for at, s in syncs if start <= at <= start + first + 0.15]
    print("TIMED %s %s first=%.1fms syncs=%d sum=%.1fms max=%.1fms rest=%.1fms after_first=%.1fms" % (
        mode, path, first * 1000, len(inside), sum(inside) * 1000, max(inside, default=0) * 1000,
        (first - sum(inside)) * 1000, (total - first) * 1000))
