#!/usr/bin/env python3
"""Plan balanced PHPUnit shards and collect JUnit timings for subsequent runs."""

import argparse
import copy
import json
import math
from pathlib import Path
import re
import statistics
import sys
import xml.etree.ElementTree as ET


ET.register_namespace("xsi", "http://www.w3.org/2001/XMLSchema-instance")

# Keep the total at twelve jobs, giving browser tests their own parallel runners.
SUITES = {"unit": 1, "kernel": 6, "functional": 2, "functional-javascript": 3}


def test_method_count(file_path):
    return max(1, len(re.findall(r"\bfunction\s+test\w*\s*\(", file_path.read_text())))


def discover_files(suite, project_root):
    files = set()
    for directory in suite.findall("directory"):
        for path in project_root.glob(directory.text.removeprefix("./")):
            files.update(path.rglob(f"*{directory.get('suffix', 'Test.php')}"))
    for file in suite.findall("file"):
        files.add(project_root / file.text)
    return sorted(path.relative_to(project_root).as_posix() for path in files)


def balance_files(files, shards, timings, project_root):
    if not 1 <= shards <= len(files):
        raise ValueError(f"Cannot split {len(files)} test files into {shards} nonempty shards")

    counts = {file: test_method_count(project_root / file) for file in files}
    seconds_per_method = [timings[file] / counts[file] for file in files if file in timings]
    fallback = statistics.median(seconds_per_method) if seconds_per_method else 1
    weights = {file: timings.get(file, counts[file] * fallback) for file in files}
    groups = [[] for _ in range(shards)]
    totals = [0.0] * shards
    # Longest first avoids clustering expensive classes. Ties are deterministic,
    # and new files get an estimate on the same scale as recorded durations.
    for file in sorted(files, key=lambda file: (-weights[file], file)):
        shard = min(range(shards), key=lambda index: (totals[index], index))
        groups[shard].append(file)
        totals[shard] += weights[file]
    return [sorted(group) for group in groups]


def read_timings(path):
    if not path.exists():
        return {}
    timings = json.loads(path.read_text())
    return {file: seconds for file, seconds in timings.items() if isinstance(seconds, (int, float)) and math.isfinite(seconds) and seconds > 0}


def write_config(root, suite_name, files, output):
    root = copy.deepcopy(root)
    testsuites = root.find("testsuites")
    testsuites.clear()
    suite = ET.SubElement(testsuites, "testsuite", {"name": suite_name})
    for file in files:
        ET.SubElement(suite, "file").text = f"./{file}"
    output.parent.mkdir(parents=True, exist_ok=True)
    ET.ElementTree(root).write(output, encoding="UTF-8", xml_declaration=True)


def plan_shards(config, output_directory, timings_path):
    root = ET.parse(config).getroot()
    project_root = config.resolve().parent
    timings = read_timings(timings_path)
    matrix = []
    for name, shards in SUITES.items():
        suite = root.find(f"./testsuites/testsuite[@name='{name}']")
        if suite is None:
            raise ValueError(f"Missing PHPUnit suite: {name}")
        files = discover_files(suite, project_root)
        groups = balance_files(files, shards, timings, project_root)
        for index, group in enumerate(groups, start=1):
            coverage = name if shards == 1 else f"{name}-{index}"
            label = {"unit": "Unit", "kernel": "Kernel", "functional": "Functional", "functional-javascript": "Functional JavaScript"}[name]
            if shards > 1:
                label += f" {index}/{shards}"
            write_config(root, name, group, output_directory / f"phpunit-{coverage}.xml")
            matrix.append({"label": label, "testsuite": name, "coverage": coverage})
            print(f"{label}: {len(group)} files ({sum(file in timings for file in group)} with recorded timings)", file=sys.stderr)
    return {"include": matrix}


def collect_timings(reports, output, source_root):
    timings = {}
    for report in sorted(reports.glob("*.xml")):
        # PHPUnit puts file and aggregate time on class suites; data-provider
        # suites have no file attribute and must not be added a second time.
        for suite in ET.parse(report).iter("testsuite"):
            if "file" not in suite.attrib:
                continue
            path = Path(suite.get("file"))
            if path.is_absolute():
                path = path.relative_to(source_root)
            if ".." in path.parts:
                raise ValueError(f"Test file is outside the project: {path}")
            seconds = float(suite.get("time", "0"))
            if math.isfinite(seconds) and seconds > 0:
                file = path.as_posix()
                timings[file] = timings.get(file, 0) + seconds
    if not timings:
        raise ValueError("No PHPUnit file timings found in JUnit reports")
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(timings, indent=2, sort_keys=True) + "\n")
    print(f"Recorded timings for {len(timings)} test files")


def parse_args():
    parser = argparse.ArgumentParser()
    commands = parser.add_subparsers(dest="command", required=True)
    plan = commands.add_parser("plan")
    plan.add_argument("--config", required=True, type=Path)
    plan.add_argument("--output-directory", required=True, type=Path)
    plan.add_argument("--timings", required=True, type=Path)
    collect = commands.add_parser("collect")
    collect.add_argument("--reports", required=True, type=Path)
    collect.add_argument("--output", required=True, type=Path)
    collect.add_argument("--source-root", default=Path("/srv/www"), type=Path)
    return parser.parse_args()


def main():
    args = parse_args()
    if args.command == "plan":
        print(json.dumps(plan_shards(args.config, args.output_directory, args.timings)))
    else:
        collect_timings(args.reports, args.output, args.source_root)


if __name__ == "__main__":
    main()
