#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
php "$root/tests/analysis-coverage.php"
php "$root/tests/analysis-coverage.php" "$root" --maintained
fixture="$(python3 -c 'import tempfile; print(tempfile.mkdtemp(prefix="ran-branch-analysis-"))')"
completed=0
cleanup_fixture() {
    local rc=$?
    python3 - "$fixture" <<'PYTHON'
import pathlib, shutil, sys, tempfile
path = pathlib.Path(sys.argv[1]).resolve()
if path.parent != pathlib.Path(tempfile.gettempdir()).resolve() or not path.name.startswith("ran-branch-analysis-"):
    raise RuntimeError("Unexpected fixture path")
shutil.rmtree(path)
PYTHON
    # Bash 3.2 reports status 0 inside an EXIT trap after a set -u abort.
    if [[ $rc -eq 0 && $completed -ne 1 ]]; then rc=1; fi
    exit "$rc"
}
trap cleanup_fixture EXIT
sed_in_place() { sed "$1" "$2" > "$2.tmp" && mv "$2.tmp" "$2"; }

# Keep configuration paths relative to an isolated copy; never mutate runtime PHP.
cp "$root/composer.json" "$root/composer.lock" "$root/phpstan.neon" "$root/phpstan-maintained.neon" "$fixture/"
ln -s "$root/vendor" "$fixture/vendor"
cp -R "$root/src" "$fixture/src"

analyze() {
    composer --no-plugins --no-interaction --working-dir="$fixture" "${analysis_command:-analyze:production}" -- --error-format=json
}
expect_coverage_fail() {
    local pattern="$1"; shift
    if php "$root/tests/analysis-coverage.php" "$@" > "$fixture/guard.log" 2>&1; then
        echo "Expected analysis-coverage failure matching: $pattern" >&2; exit 1
    fi
    grep -q "$pattern" "$fixture/guard.log"
}
assert_diagnostics() {
    php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
foreach (array_slice($argv, 2) as $spec) {
    [$file, $id, $needle] = explode("|", $spec, 3);
    $matched = false;
    foreach ($report["files"][realpath($file)]["messages"] ?? [] as $message) {
        if (($message["identifier"] ?? "") === $id && ($needle === "" || str_contains($message["message"], $needle))) {
            $matched = true;
            break;
        }
    }
    if (!$matched) {
        fwrite(STDERR, "Missing expected analysis diagnostic for $file ($id).\n");
        exit(1);
    }
}
' "$@"
}

if ! analyze > "$fixture/clean.json" 2> "$fixture/clean.log"; then
    cat "$fixture/clean.log" "$fixture/clean.json" >&2
    echo 'Unmodified production source analysis failed.' >&2
    exit 1
fi

# Insert a diagnostic into a shipped production class and verify the exact reported identifier.
php -r '$p=$argv[1];$s=str_replace("final class BranchDeploymentRunner {","final class BranchDeploymentRunner { public function analysis_probe(): void { ran_branch_analysis_probe_missing(); }",file_get_contents($p),$c);if($c!==1||file_put_contents($p,$s)===false){exit(1);}' "$fixture/src/Runtime/BranchDeploymentRunner.php"
status=0
analyze > "$fixture/invalid.json" 2> "$fixture/invalid.log" || status=$?
if [[ "$status" -ne 1 ]]; then
    cat "$fixture/invalid.log" "$fixture/invalid.json" >&2
    echo "Expected production source analysis failure, received $status." >&2
    exit 1
fi
assert_diagnostics "$fixture/invalid.json" "$fixture/src/Runtime/BranchDeploymentRunner.php|function.notFound|ran_branch_analysis_probe_missing"
echo 'Production source analysis positive/negative contract passed.'

# Root-inclusive selection must pick up new files without editing a named file list.
cp "$root/src/Runtime/BranchDeploymentRunner.php" "$fixture/src/Runtime/BranchDeploymentRunner.php"
mkdir -p "$fixture/new product/contracts" "$fixture/src/tests"
for path in root-contract.php 'new product/contracts/split.php' src/tests/runtime-contract.php; do
    printf '<?php\nran_branch_new_contract_missing();\n' > "$fixture/$path"
done
php "$root/tests/analysis-coverage.php" "$fixture"
status=0
analyze > "$fixture/new.json" 2> "$fixture/new.log" || status=$?
test "$status" -eq 1
assert_diagnostics "$fixture/new.json" \
    "$fixture/root-contract.php|function.notFound|ran_branch_new_contract_missing" \
    "$fixture/new product/contracts/split.php|function.notFound|ran_branch_new_contract_missing" \
    "$fixture/src/tests/runtime-contract.php|function.notFound|ran_branch_new_contract_missing"
rm "$fixture/root-contract.php" "$fixture/new product/contracts/split.php" "$fixture/src/tests/runtime-contract.php"

# Nearest-downgrade level 7 and narrowed scope must fail closed on production config (maintained level 7 is checked below).
sed 's/level: 8/level: 7/' "$root/phpstan.neon" > "$fixture/phpstan.neon"
expect_coverage_fail 'Review inclusive analysis scope' "$fixture"
cp "$root/phpstan.neon" "$fixture/phpstan.neon"
sed_in_place 's/- \.$/- src/' "$fixture/phpstan.neon"
expect_coverage_fail 'Review inclusive analysis scope' "$fixture"
cp "$root/phpstan.neon" "$fixture/phpstan.neon"

printf '<?php\n' > "$fixture/NewContract.PHP"
expect_coverage_fail 'Unsupported PHP extension' "$fixture"
rm "$fixture/NewContract.PHP"
for spec in 'contract-tool|<?php' 'alternate-contract.inc|<?PHP' 'contract-tool|<?='; do
    printf '#!/usr/bin/env php\n%s\n' "${spec#*|}" > "$fixture/${spec%%|*}"
    expect_coverage_fail 'PHP outside lowercase .php' "$fixture"
    rm "$fixture/${spec%%|*}"
done

# 3 representative non-.php extensions (template, extensionless, data) across HTML, BOM, >1KiB, and short-echo preambles.
for spec in 'template.phtml|html' 'template.phtml|bom' 'template|long' 'template.json|echo'; do
    path="${spec%%|*}"
    case "${spec#*|}" in
        html) printf '<div>Preview</div><?php function ran_branch_template_probe(): int { return "invalid"; }' > "$fixture/$path" ;;
        bom)  printf '\357\273\277<div>Preview</div><?php function ran_branch_template_probe(): int { return "invalid"; }' > "$fixture/$path" ;;
        long) printf '%1024s<div>Preview</div><?php function ran_branch_template_probe(): int { return "invalid"; }' '' > "$fixture/$path" ;;
        echo) printf '<div>Preview</div><?= 1;' > "$fixture/$path" ;;
    esac
    expect_coverage_fail 'PHP outside lowercase .php' "$fixture"
    rm "$fixture/$path"
done

# PHP short tags execute when enabled, so discovery must not depend on the invoking ini.
printf '<? echo "ran-short-tag-executed"; ?>' > "$fixture/short-tag.phtml"
test "$(php -d short_open_tag=1 "$fixture/short-tag.phtml")" = ran-short-tag-executed
printf '<div>Preview</div><? echo "ran-short-tag-executed"; ?>' > "$fixture/short-tag.phtml"
for setting in 0 1; do
    if php -d "short_open_tag=$setting" "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
    grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
done
rm "$fixture/short-tag.phtml"

printf '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><example/>' > "$fixture/declaration.xml"
php "$root/tests/analysis-coverage.php" "$fixture"
for source in '<?xmlfoo echo "invalid"; ?>' '<?xml version="1.0"?><example/><? echo "invalid"; ?>'; do
    printf '%s' "$source" > "$fixture/declaration.xml"
    expect_coverage_fail 'PHP outside lowercase .php' "$fixture"
done
rm "$fixture/declaration.xml"
printf 'Example: <div>Preview</div><?php echo 1;\n' > "$fixture/example.md"
php "$root/tests/analysis-coverage.php" "$fixture"
rm "$fixture/example.md"
# The actual Bash declaration makes embedded fixture text inert; the suffix alone cannot do so.
printf '#!/usr/bin/env bash\nprintf "<div><?php echo 1;"\n' > "$fixture/example.sh"
php "$root/tests/analysis-coverage.php" "$fixture"
sed_in_place '1d' "$fixture/example.sh"
expect_coverage_fail 'PHP outside lowercase .php' "$fixture"
printf '#!/usr/bin/env bash\n<?php echo 1;\n' > "$fixture/example.sh"
expect_coverage_fail 'PHP outside lowercase .php' "$fixture"
rm "$fixture/example.sh"

# Raising phpVersion hides a real PHP 8.4 function from PHPStan; the independent guard must reject it on both profiles.
printf '<?php\nfunction ran_branch_floor_probe(string $value): string { return mb_trim($value); }\n' > "$fixture/floor-probe.php"
if analyze > "$fixture/floor.json" 2> "$fixture/floor.log"; then exit 1; fi
grep -q 'function.notFound' "$fixture/floor.json"
sed_in_place 's/phpVersion: 80300/phpVersion: 80400/' "$fixture/phpstan.neon"
analyze > "$fixture/floor-raised.json" 2> "$fixture/floor-raised.log"
for profile in phpstan.neon phpstan-maintained.neon; do
    sed 's/phpVersion: 80300/phpVersion: 80400/' "$root/$profile" > "$fixture/$profile"
    args=(); [[ "$profile" == phpstan-maintained.neon ]] && args=(--maintained)
    expect_coverage_fail 'Review inclusive analysis scope' "$fixture" ${args[@]+"${args[@]}"}
    cp "$root/$profile" "$fixture/$profile"
done
rm "$fixture/floor-probe.php"

# Explicit role exemptions exclude only repository-root development directories.
mkdir "$fixture/tests" "$fixture/scripts"
printf '<?php\n' > "$fixture/tests/development.php"
printf '<?php\n' > "$fixture/scripts/development.php"
php "$root/tests/analysis-coverage.php" "$fixture"
printf '\tstubFiles:\n\t\t- src/Runtime/BranchDeploymentRunner.php\n' >> "$fixture/phpstan.neon"
expect_coverage_fail 'Effective PHPStan selection differs' "$fixture"
cp "$root/phpstan.neon" "$fixture/phpstan.neon"
echo 'Inclusive production analysis, untracked split-file, anchored-role and unsupported-extension controls passed.'

# Maintained analysis must cover future development files as well as product roots.
analysis_command=analyze:maintained
cp -R "$root/tests/." "$fixture/tests/"
cp -R "$root/scripts/." "$fixture/scripts/"
php "$root/tests/analysis-coverage.php" "$fixture" --maintained
mkdir -p "$fixture/tests/build"
php -r '$zip=new ZipArchive();$zip->open($argv[1],ZipArchive::CREATE);$zip->addFromString("plugin.php","<?php echo 1;");$zip->close();' "$fixture/tests/build/archive-proof"
php "$root/tests/analysis-coverage.php" "$fixture" --maintained
mv "$fixture/tests/build/archive-proof" "$fixture/archive-outside"
expect_coverage_fail 'PHP outside lowercase .php' "$fixture" --maintained
rm "$fixture/archive-outside"
printf 'PK\003\004<div><?php function ran_branch_fake_archive(): int { return "invalid"; }' > "$fixture/tests/build/fake-archive.tpl"
expect_coverage_fail 'PHP outside lowercase .php' "$fixture" --maintained
rm "$fixture/tests/build/fake-archive.tpl"
mkdir -p "$fixture/.phpunit.cache"
printf '{"version":2,"defects":[],"times":{"ExampleTest::test_case with data set \\"<?php\\"":0.001}}' > "$fixture/.phpunit.cache/test-results"
php "$root/tests/analysis-coverage.php" "$fixture"
php "$root/tests/analysis-coverage.php" "$fixture" --maintained
printf '<div><?php echo 1;' > "$fixture/.phpunit.cache/test-results"
expect_coverage_fail 'PHP outside lowercase .php' "$fixture" --maintained
rm -rf "$fixture/.phpunit.cache"
printf '<div><? echo "invalid"; ?>' > "$fixture/tests/short-tag.tpl"
expect_coverage_fail 'PHP outside lowercase .php' "$fixture" --maintained
rm "$fixture/tests/short-tag.tpl"
for path in tests/preview.tpl scripts/preview tests/build-neighbour/preview.tpl tests/build/preview.tpl tests/preview.sh; do
    mkdir -p "$(dirname "$fixture/$path")"
    printf '<div>Preview</div><?php function ran_branch_template_probe(): int { return "invalid"; }' > "$fixture/$path"
    expect_coverage_fail 'PHP outside lowercase .php' "$fixture" --maintained
    rm "$fixture/$path"
done

# Batch the 4 new-file maintained probes and neighbouring internal-API probe into one negative run, then verify clean recovery.
for path in tests/new-contract.php scripts/new-tool.php root-contract.php tests/build/new-contract.php; do
    printf '<?php\nran_branch_maintained_probe_missing();\n' > "$fixture/$path"
done
printf '<?php\n(new PHPStan\\DependencyInjection\\NeonAdapter(array()))->load("missing");\n' > "$fixture/tests/outside-exception.php"
php "$root/tests/analysis-coverage.php" "$fixture" --maintained
status=0
analyze > "$fixture/maintained-invalid.json" 2> "$fixture/maintained-invalid.log" || status=$?
test "$status" -eq 1
assert_diagnostics "$fixture/maintained-invalid.json" \
    "$fixture/tests/new-contract.php|function.notFound|ran_branch_maintained_probe_missing" \
    "$fixture/scripts/new-tool.php|function.notFound|ran_branch_maintained_probe_missing" \
    "$fixture/root-contract.php|function.notFound|ran_branch_maintained_probe_missing" \
    "$fixture/tests/build/new-contract.php|function.notFound|ran_branch_maintained_probe_missing" \
    "$fixture/tests/outside-exception.php|phpstanApi.constructor|"
rm "$fixture/tests/new-contract.php" "$fixture/scripts/new-tool.php" "$fixture/root-contract.php" "$fixture/tests/build/new-contract.php" "$fixture/tests/outside-exception.php"
analyze > "$fixture/maintained-clean.json" 2> "$fixture/maintained-clean.log" || { cat "$fixture/maintained-clean.log" "$fixture/maintained-clean.json" >&2; exit 1; }

for directive in '@phpstan-ignore-next-line' '@PHPSTAN-IGNORE phpstanApi.constructor'; do
    printf '<?php\n// %s\n' "$directive" > "$fixture/tests/unreviewed.php"
    expect_coverage_fail 'Review new or changed analysis exemptions' "$fixture" --maintained
    rm "$fixture/tests/unreviewed.php"
done
# An unchanged reason cannot be moved onto another occurrence in the same file.
coverage_original="$(cat "$fixture/tests/analysis-coverage.php")"
php -r '$p=$argv[1];$s=file_get_contents($p);$s=str_replace("// @phpstan-ignore phpstanApi.method (Use the locked CLI exclusion predicate rather than an approximation.)\n", "// @phpstan-ignore phpstanApi.method (Use the locked CLI exclusion predicate rather than an approximation.)\n\t(new PHPStan\\DependencyInjection\\NeonAdapter(array()))->load(null);\n",$s);file_put_contents($p,$s);' "$fixture/tests/analysis-coverage.php"
expect_coverage_fail 'Review new or changed analysis exemptions' "$fixture" --maintained
printf '%s\n' "$coverage_original" > "$fixture/tests/analysis-coverage.php"
for change in level exclusion ignore; do
    cp "$root/phpstan-maintained.neon" "$fixture/phpstan-maintained.neon"
    case "$change" in
        level) sed_in_place 's/level: 8/level: 7/' "$fixture/phpstan-maintained.neon" ;;
        exclusion) printf '\t\t\t- tests/*\n' >> "$fixture/phpstan-maintained.neon" ;;
        ignore) printf '\tignoreErrors: []\n' >> "$fixture/phpstan-maintained.neon" ;;
    esac
    expect_coverage_fail 'Review inclusive analysis scope' "$fixture" --maintained
done
echo 'Maintained root, test/script discovery, minimum level and exact internal-API exemption controls passed.'
completed=1
