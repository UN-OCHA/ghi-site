"""Check shard completeness, balancing and the JUnit timing round trip."""

import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
import xml.etree.ElementTree as ET


SPEC = importlib.util.spec_from_file_location("sharding", Path(__file__).with_name("build-phpunit-shard.py"))
SHARDING = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(SHARDING)
PROJECT_ROOT = Path(__file__).resolve().parents[2]


class PhpUnitShardsTest(unittest.TestCase):

    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.directory = Path(temporary.name)

    def write_test_file(self, name, methods=1):
        path = self.directory / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("<?php\n" + "\n".join(f"public function testCase{index}() {{}}" for index in range(methods)))
        return name

    def test_longest_files_are_distributed_without_loss_or_duplication(self):
        files = [self.write_test_file(f"{letter}Test.php") for letter in "abcdef"]
        timings = dict(zip(files, [90, 1, 80, 1, 70, 1]))
        groups = SHARDING.balance_files(files, 2, timings, self.directory)
        self.assertEqual(sorted(files), sorted(file for group in groups for file in group))
        # Round-robin would put all three slow classes together (240 seconds).
        self.assertEqual(150, max(sum(timings[file] for file in group) for group in groups))
        self.assertEqual(groups, SHARDING.balance_files(list(reversed(files)), 2, timings, self.directory))

    def test_cold_cache_and_new_files_use_test_method_counts(self):
        files = [self.write_test_file(f"{letter}Test.php", methods) for letter, methods in zip("abcde", [8, 1, 7, 1, 1])]
        groups = SHARDING.balance_files(files, 2, {}, self.directory)
        self.assertEqual([9, 9], [sum(SHARDING.test_method_count(self.directory / file) for file in group) for group in groups])
        # A recorded class duration calibrates estimates for new classes.
        self.assertEqual(groups, SHARDING.balance_files(files, 2, {files[0]: 80}, self.directory))

    def test_rejects_empty_shards(self):
        file = self.write_test_file("OneTest.php")
        for shards in (0, 2):
            with self.subTest(shards=shards), self.assertRaises(ValueError):
                SHARDING.balance_files([file], shards, {}, self.directory)

    def test_discovery_includes_nested_directories_and_explicit_files_once(self):
        expected = [self.write_test_file("module/tests/ExampleTest.php"), self.write_test_file("module/tests/nested/OtherTest.php")]
        self.write_test_file("module/tests/TestBase.php")
        suite = ET.fromstring('<testsuite><directory>./*/tests</directory><file>module/tests/ExampleTest.php</file></testsuite>')
        self.assertEqual(expected, SHARDING.discover_files(suite, self.directory))

    def test_real_plan_preserves_every_test_file_and_phpunit_settings(self):
        source = ET.parse(PROJECT_ROOT / "phpunit.xml").getroot()
        matrix = SHARDING.plan_shards(PROJECT_ROOT / "phpunit.xml", self.directory, self.directory / "missing.json")
        self.assertEqual(12, len(matrix["include"]))
        self.assertEqual(12, len({row["coverage"] for row in matrix["include"]}))
        for name, count in SHARDING.SUITES.items():
            actual = []
            rows = [row for row in matrix["include"] if row["testsuite"] == name]
            self.assertEqual(count, len(rows))
            for row in rows:
                config = ET.parse(self.directory / f"phpunit-{row['coverage']}.xml").getroot()
                self.assertEqual(source.attrib, config.attrib)
                for tag in ("php", "source", "coverage", "extensions"):
                    self.assertEqual(ET.tostring(source.find(tag)), ET.tostring(config.find(tag)))
                self.assertEqual(1, len(config.find("testsuites")))
                files = [file.text.removeprefix("./") for file in config.findall("./testsuites/testsuite/file")]
                self.assertTrue(files)
                actual.extend(files)
            expected = SHARDING.discover_files(source.find(f"./testsuites/testsuite[@name='{name}']"), PROJECT_ROOT)
            self.assertEqual(expected, sorted(actual))

    def test_junit_timings_include_datasets_and_multiple_classes_once(self):
        (self.directory / "junit-1.xml").write_text('''<testsuites><testsuite time="99">
          <testsuite file="/srv/www/html/modules/custom/example/tests/src/Kernel/ExampleTest.php" time="12.5">
            <testcase time="2.5"/><testsuite time="10"><testcase time="10"/></testsuite>
          </testsuite>
          <testsuite file="/srv/www/html/modules/custom/example/tests/src/Kernel/ExampleTest.php" time="3"/>
          <testsuite file="/srv/www/html/modules/custom/example/tests/src/Kernel/SkippedTest.php" time="0"/>
        </testsuite></testsuites>''')
        (self.directory / "junit-2.xml").write_text('<testsuites><testsuite file="./html/modules/custom/example/tests/src/Kernel/OtherTest.php" time="8"/></testsuites>')
        output = self.directory / "timings.json"
        SHARDING.collect_timings(self.directory, output, Path("/srv/www"))
        self.assertEqual({"html/modules/custom/example/tests/src/Kernel/ExampleTest.php": 15.5, "html/modules/custom/example/tests/src/Kernel/OtherTest.php": 8}, SHARDING.read_timings(output))

    def test_rejects_missing_reports_and_files_outside_project(self):
        output = self.directory / "timings.json"
        with self.assertRaises(ValueError):
            SHARDING.collect_timings(self.directory, output, Path("/srv/www"))
        for file in ("/other/project/ExampleTest.php", "../ExampleTest.php"):
            with self.subTest(file=file):
                (self.directory / "junit.xml").write_text(f'<testsuites><testsuite file="{file}" time="8"/></testsuites>')
                with self.assertRaises(ValueError):
                    SHARDING.collect_timings(self.directory, output, Path("/srv/www"))

    def test_ignores_invalid_or_unmeasured_durations(self):
        output = self.directory / "timings.json"
        output.write_text(json.dumps({"valid.php": 10, "zero.php": 0, "negative.php": -1, "nan.php": float("nan"), "unknown.php": "unknown"}))
        self.assertEqual({"valid.php": 10}, SHARDING.read_timings(output))


if __name__ == "__main__":
    unittest.main()
