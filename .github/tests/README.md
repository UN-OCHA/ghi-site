# CI test sharding

`build-phpunit-shard.py` owns the PHPUnit matrix: one Unit job, six Kernel shards,
two Functional shards and three Functional JavaScript shards. Change `SUITES` to
adjust the allocation. Test files come from the corresponding suites in the root
`phpunit.xml`, including nested test directories.

The build job creates all shard configurations together and uploads them as one
`phpunit-shards` artifact. Each file runs exactly once in its suite. Bootstrap,
coverage, PHP settings and PHPUnit extensions are retained from `phpunit.xml`.
The generated configurations use project-relative paths and must be placed in
the project root before execution. CI copies them to `/srv/www`.

Files with the longest recorded durations are assigned first to the lightest
shard. Without timings, the planner estimates work from test-method counts.
New files use that count scaled by the suite's median recorded time per method.

Each PHPUnit job uploads `phpunit-results-*` JUnit artifacts, retained for 14 days,
even on failure. After the whole matrix succeeds, the Coverage job collects file
durations and saves a timing cache for the next run. GitHub scopes PR caches to
the PR merge ref, so a new PR normally starts with estimates and later runs of
that PR use measured durations. The cache is optional; missing timings never
exclude tests. Coverage collection and merging still include every shard.

Run the planner checks with:

```sh
python3 -m unittest discover -s .github/tests -p 'test_*.py'
actionlint .github/workflows/run-tests.yml
```

Inspect a plan locally with:

```sh
python3 .github/tests/build-phpunit-shard.py plan --config phpunit.xml --timings /tmp/phpunit-timings.json --output-directory /tmp/phpunit-shards
```

To rebuild timing data from downloaded JUnit artifacts, use:

```sh
python3 .github/tests/build-phpunit-shard.py collect --reports /tmp/phpunit-results --output /tmp/phpunit-timings.json
```

The collector expects CI file paths under `/srv/www`; use `--source-root /var/www`
for reports produced by the local Docksal environment.
