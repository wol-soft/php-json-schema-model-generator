# CLAUDE.md

## Clarification policy

Before starting any non-trivial task — one that has more than one degree of freedom, including
architectural choices, naming decisions, scope boundaries, approach selection, or any other point
where multiple valid implementations exist — Claude must identify every such ambiguity and ask the
user to resolve it.

Rules:

- When there are multiple clarifying questions to ask, ask them **one at a time**, in order of
  dependency (earlier answers may resolve later questions). Wait for the answer before asking the
  next question. This allows the user to discuss each point in depth without being overwhelmed by
  a wall of questions.
- If new ambiguities emerge during execution that were not foreseeable upfront, pause and ask
  follow-up questions before proceeding past that decision point.
- For high-stakes decisions (architecture, scope, data model, API shape, behaviour changes) always
  block and wait for an explicit answer.
- For low-stakes decisions (minor naming, formatting, trivially reversible choices) Claude may
  proceed with a clearly stated assumption rather than blocking, but must make the assumption
  visible so the user can correct it.
- There must be no silent interpretation or interpolation of under-specified tasks. If something is
  unclear, ask. Do not guess and proceed.
- For multi-phase implementations, **never start the next phase without an explicit go-ahead from
  the user**. After completing a phase, summarise what was done and wait for confirmation before
  proceeding.

When generating a new CLAUDE.md for a repository, include this clarification policy verbatim as a
preamble before all other content.

---

## Review notes

- Check each note: is it correct, is the proposed fix the best one, is there a better or deeper fix? Skip wrong
  notes and explain why.
- Finish with a summary table: one row per note, action taken, reasoning (including rejections and deviations).
- At session end, save non-obvious corrections or confirmations as `feedback` memories (pointer in `MEMORY.md`).
  Skip one-off fixes, rules already in this file and trivial mistakes.

## Commands

```bash
composer update
./vendor/bin/phpunit [tests/Basic/BasicSchemaGenerationTest.php] [--filter testMethodName] [--testdox]
```

- Tests generate classes into `sys_get_temp_dir()/PHPModelGeneratorTest_<id>/Schema/Models/` (`MODEL_TEMP_PATH`);
  failed classes are dumped to `./failed-classes/`.
- Full suite: save the output to a file, analyse it, then delete it:

```bash
php -d memory_limit=256M ./vendor/bin/phpunit --no-coverage --display-warnings 2>&1 | sed 's/\x1b\[[0-9;]*m//g' > /tmp/phpunit-output.txt; tail -5 /tmp/phpunit-output.txt
grep -E "FAIL|ERROR|WARN|Tests:" /tmp/phpunit-output.txt
```

## Graphify

Indexes `wol-soft/php-json-schema-model-generator` and `wol-soft/php-json-schema-model-generator-production`. Prefer
it over grep for structure; load the deferred tools with `ToolSearch` first.

- `graphify_find` (definitions), `query_graph` (how it works), `graphify_callers` / `graphify_node` (callers),
  `graphify_impact` / `graphify_tests_for` (impact, tests), `graphify_file_neighbors` (`symbols_only` for outlines of
  large files such as `PropertyFactory.php`).
- Trust an answer only if its `commitSha` equals `git rev-parse HEAD`; otherwise read the current files.
- Confirm edges below 1.0 confidence in the source. `graphify_rank_files` is a hint only.
- Literal text (exception wording, config values, templates): grep.
- Do not write to the shared memory (`remember`, `save_wiki_page`) unless asked.

## Architecture

Pipeline: `SchemaProviderInterface` → `SchemaProcessor` + `PropertyFactory` (build a `Schema`) → post processors →
`RenderQueue`. `ModelGenerator` orchestrates it with a `GeneratorConfiguration`.

- `PropertyFactory::create` resolves `$ref`, delegates `object` to `processSchema`, builds other types as `Property`,
  then runs Draft modifiers for every covered type (`getCoveredTypes` always includes `'any'`) in order.
- Draft (`src/Draft/`): per-type `Element/Type` holds ordered `ModifierInterface`s; validator factories
  (`Model/Validator/Factory/`) are keyed to schema keywords and run as modifiers.
- Compositions (`Factory/Composition/`): `BranchTypeInheritance`, `BranchTypeConflictChecker` and
  `CompositionTypeTransfer` (in `Composition/Type/`) handle branch types.
- `NumberRetyper` is the single place that retypes a `number` narrowed to `int` or `int | float` (type check and
  integer default only). `NumericCastDecorator` casts a number to the property's type at render time; type checks,
  range keywords and enum/const comparisons judge a number by its value.
- Internal post processors (`PostProcessor/Internal/`) always run; `ExtendObjectPropertiesMatchingPattern...` runs
  first, `LiteralValueValidation...` is skipped by `setGenerationTimeValueValidation(false)`;
  `SerializationPostProcessor` is added per run when serialization is on. Optional ones are user-configured.
- Templates: `.phptpl` in `src/Templates/` and `PostProcessor/Templates/`.

## Testing

- Base class `AbstractPHPModelGeneratorTestCase`; `tests/manual/` is excluded from the suite.
- Each `(schema, GeneratorConfiguration)` pair is generated once per test class and reused by its other tests, so a data
  set costs no generation. Put values into data providers with a named key per case; different behaviours of one schema
  may still share a test method with inline section comments. Avoid monoliths and single-assertion tests alike.
- Data provider dimensions must change the generated class or the expected result; no full product of independent
  dimensions. Use the providers of the base class, never copy a provider.
- Every generating test declares its drafts with `#[ApplicableDrafts]`. `TestStructureTest` checks this, copied
  providers and the schema directories; its exception lists only get shorter.
- Schema files (`tests/Schema/**/*.json`): object values are always expanded over multiple lines, never inline
  (`"name": {` ⏎ `"type": "string"` ⏎ `}`); scalars stay on one line.
- Every enumerated edge case gets a test.
- Assert the **complete** exception message with one `assertSame($expected, $exception->getMessage())`, never several
  `assertStringContainsString`. Regex only for dynamic parts (paths, uniqid). Multi-line messages are heredocs
  (`<<<MSG` with values, `<<<'MSG'` without) inlined into the assertion, never `sprintf` with `\n` or concatenation.

## Generator rules

- Reject invalid or contradictory schemas early with `SchemaException` (e.g. contradictory `allOf` types); never
  generate silently broken code.
- Filter callables (`FilterInterface::getFilter()`) run in generated code without the generator: they must live in
  `php-json-schema-model-generator-production`. Fix missing type hints there; no wrapper class here.
- Processing logic goes in processors, modifications in post processors, rules in validators, output in templates.
- Solve the general case, not the example at hand.
- Stay within the minimum PHP version in `composer.json`.

## Exception messages

Classes live in the production repo; wording stays consistent across both.

- Quote every interpolated identifier in single quotes, also placeholders (`'additional property'`) and the
  class-name placeholder of base validators: `"Value for '$propertyName' must not be smaller than {$this->minimum}"`.
- No trailing periods; two clauses use a colon: `"... additional items: expected %s items, got %s"`.
- Quote each list entry: `['additional1', 'additional2']`.
- `InvalidTypeException`: the expected side uses internal type names (`'int'`, `'bool'`, `'float'`, ...); the "got" side
  is `gettype()` verbatim (`"integer"`, `"double"`, `"NULL"`) or the class name. Never normalise one to the other;
  a test asserting `"got int"` only passes via substring matching, so fix it.
- Format enum/const values with `MessageFormatter::format()`; add cases there, never hand-roll.
- Generator and production exceptions can share a literal prefix (`"Filter %s is not compatible with..."`,
  `"Invalid type for "`): grep the other repo for the phrase before editing.
- After a wording change grep both repos' `tests/` and `docs/source/` for the old phrase.

## Workflow

- **Staging:** stage all relevant files with `git add` as soon as the work is done. Never stage `.claude/` files
  (`git restore --staged` if they appear).
- **Diff review before staging (mandatory):** check the diff against these rules and grep it for `Stage `, `Phase `,
  `decision `, `§` and `#<number>`; rewrite matches in source, tests and production-library code. The
  production-library checkout is bound by the same rules.
- **Touched files:** sweep the whole file for pre-existing violations (plan references, single-letter variables,
  leading backslashes, missing imports, copied docblocks, PHPCS errors) and fix them in the same change. Flag
  it first only if it would balloon into an unrelated refactor. Same for the production library.
- **Tracking:** per GitHub issue or investigation keep notes in `.claude/issues/<number>/` or `.claude/topics/<slug>/`
  (stub `implementation-plan.md` or `analysis.md` before any code, updated as work progresses). Never commit them,
  not even on feature branches; delete the directory in the final commit before merging to `master`.
- Every plan has a docs step: audit `docs/source/` (RST), `README.md` and other user docs for affected content.
- Record every non-obvious design decision: option chosen, each rejected alternative, and why it was ruled out.

## Code style

- Read files with the `Read` tool (`offset`/`limit`), never `sed`, `head`, `tail`, `cat` or `awk`.
- No single-character variable names. No underscore prefix on locals (`$branchContainsMatches`), including locals in
  generated template code; the prefix is for class members only.
- `use` import every class, including global ones (`TypeError`, `stdClass`, Reflection); never `\TypeError`.
- Docblocks only when they add information: omit `@package`, `Class Name` and name-restating prose; no copied `@param`
  texts.
- Generated union types have spaces around the pipe: `int | string | null`.
- No plan references in code, comments, docblocks, filenames or fixture descriptions: no `Phase N`, `decision N.N`,
  `§N.N`, `#123` as an explanation, source line numbers or `.claude/` documents. Describe what the code does or why.
  ❌ `// Phase 2 guarantees uniform spaces` ✅ `// Static rejection guarantees uniform spaces`
- In non-obvious comments name the rejected alternative and why it fails, plus a test named after the scenario.
  ✅ `// Always Input - do NOT classify against outputTypes: {type: integer} under a stringToInt filter must
  validate the raw input, or string '50' would pass after the transform.`

## Quality gates

- Run `./vendor/bin/phpcs --standard=phpcs.xml <changed-files>` before committing and fix everything. Ask the user
  before applying or disabling a newly triggering rule, then update `phpcs.xml`.
- Pull requests: check qlty.sh (`https://qlty.sh/gh/wol-soft/projects/php-json-schema-model-generator/pull/<PR_NUMBER>/issues`
  after triggering the scan in the UI, and `.../coverage`); resolve or justify every finding and cover changed lines.

### Never narrow test scope to evade failures

- A test that exposes a bug means fix the bug. Never simplify, remove, skip or weaken a test, or swap its schema for
  an easier one: the original is the spec. A wrong assertion is fixed with an explicit justification.
- A deeper issue surfaced by the straightforward case is the issue to solve; if not now, track it and keep the test
  marked as expected to fail.
- Probes and reproduction scripts too: an unexpected result from valid input is a real bug, so document the exact
  reproduction and output. Change a probe only if its input was invalid, and say why.

### Every bug found

- Acknowledge it in prose when found: failure mode, code path, minimal reproducer.
- Write a reproducing test first: red, fix, green. A deferred bug keeps a test that fails visibly (expected
  exception plus an assertion of the current wrong behaviour).
- Choose a path explicitly:
  1. **Fix now** (default), unless it balloons into an unrelated refactor.
  2. **Defer** only if truly out of scope. Needs a tracking entry (`.claude/topics/<slug>/`, failing test or the
     plan's review list) and an in-code surfacing mechanism (failing test, `throw new LogicException(...)`,
     assertion; a comment alone is not enough). State both in the response.
  3. **Reject as not-a-bug**, explaining the missed constraint and fixing misleading comments, tests or docs.
- Routing around a bug is forbidden: removing a test, swapping a fixture, narrowing an assertion, avoiding the
  subsystem or skipping a "rare" edge case all hide it.
- A previously passing test failing after your edit is your bug (or a wrong test to fix explicitly), never
  "pre-existing brittleness".
