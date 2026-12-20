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
sed_in_place() {
    local expr="$1"
    local file="$2"
    sed "$expr" "$file" > "$file.tmp" && mv "$file.tmp" "$file"
}

# Keep configuration paths relative to an isolated copy; never mutate runtime PHP.
cp "$root/composer.json" "$root/composer.lock" "$root/phpstan.neon" "$root/phpstan-maintained.neon" "$fixture/"
ln -s "$root/vendor" "$fixture/vendor"
cp -R "$root/src" "$fixture/src"

analyze() {
    composer --no-plugins --no-interaction --working-dir="$fixture" "${analysis_command:-analyze:production}" -- --error-format=json
}

if ! analyze > "$fixture/clean.json" 2> "$fixture/clean.log"; then
    cat "$fixture/clean.log" "$fixture/clean.json" >&2
    echo 'Unmodified production source analysis failed.' >&2
    exit 1
fi

# Insert a diagnostic into a shipped production class.
php -r '
$path = $argv[1];
$source = file_get_contents($path);
$source = str_replace(
    "final class BranchDeploymentRunner {",
    "final class BranchDeploymentRunner { public function analysis_probe(): void { ran_branch_analysis_probe_missing(); }",
    $source,
    $count
);
if ($count !== 1 || file_put_contents($path, $source) === false) {
    fwrite(STDERR, "Cannot prepare production source analysis probe.\n");
    exit(1);
}
' "$fixture/src/Runtime/BranchDeploymentRunner.php"

status=0
analyze > "$fixture/invalid.json" 2> "$fixture/invalid.log" || status=$?
if [[ "$status" -ne 1 ]]; then
    cat "$fixture/invalid.log" "$fixture/invalid.json" >&2
    echo "Expected production source analysis failure, received $status." >&2
    exit 1
fi

# A tooling/configuration failure is not evidence that the production file was analyzed.
php -r '
$report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$path = realpath($argv[2]);
foreach ($report["files"][$path]["messages"] ?? [] as $message) {
    if (
        ($message["identifier"] ?? "") === "function.notFound"
        && str_contains($message["message"], "ran_branch_analysis_probe_missing")
    ) {
        exit(0);
    }
}
fwrite(STDERR, "Missing expected production source analysis diagnostic.\n");
exit(1);
' "$fixture/invalid.json" "$fixture/src/Runtime/BranchDeploymentRunner.php"

echo 'Production source analysis positive/negative contract passed.'

# Root-inclusive selection must pick up new files without editing a named file list.
cp "$root/src/Runtime/BranchDeploymentRunner.php" "$fixture/src/Runtime/BranchDeploymentRunner.php"
mkdir -p "$fixture/new product/contracts" "$fixture/src/tests"
for path in root-contract.php 'new product/contracts/split.php' src/tests/runtime-contract.php; do
    printf '<?php\nran_branch_new_contract_missing();\n' > "$fixture/$path"
    php "$root/tests/analysis-coverage.php" "$fixture"
    if analyze > "$fixture/new.json" 2> "$fixture/new.log"; then
        echo 'New production PHP escaped actual analysis.' >&2; exit 1
    fi
    php -r '$r=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);foreach($r["files"][realpath($argv[2])]["messages"]??[] as $m){if(($m["identifier"]??"")==="function.notFound"&&str_contains($m["message"],"ran_branch_new_contract_missing")){exit(0);}}exit(1);' "$fixture/new.json" "$fixture/$path"
    rm "$fixture/$path"
done
# Each profile must reject every former level, including the nearest downgrade.
for profile in phpstan.neon phpstan-maintained.neon; do
    args=(); [[ "$profile" == phpstan-maintained.neon ]] && args=(--maintained)
    for level in 5 6 7; do
        sed "s/level: 8/level: $level/" "$root/$profile" > "$fixture/$profile"
        if php "$root/tests/analysis-coverage.php" "$fixture" ${args[@]+"${args[@]}"} > "$fixture/guard.log" 2>&1; then
            echo "Lowered $profile to $level escaped." >&2; exit 1
        fi
        grep -q 'Review inclusive analysis scope' "$fixture/guard.log"
    done
    cp "$root/$profile" "$fixture/$profile"
done
# Configuration reductions fail even when today's source would still be covered.
sed_in_place 's/- \.$/- src/' "$fixture/phpstan.neon"
if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then
    echo 'Narrowed analysis scope escaped.' >&2; exit 1
fi
grep -q 'Review inclusive analysis scope' "$fixture/guard.log"
cp "$root/phpstan.neon" "$fixture/phpstan.neon"
printf '<?php\n' > "$fixture/NewContract.PHP"
if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'Unsupported PHP extension' "$fixture/guard.log"
rm "$fixture/NewContract.PHP"
for header in '<?php' '<?PHP' '<?='; do
    for path in contract-tool alternate-contract.inc; do
        printf '#!/usr/bin/env php\n%s\n' "$header" > "$fixture/$path"
        if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
        grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
        rm "$fixture/$path"
    done
done
# Unknown extensions are executable candidates too; inert formats are explicit, not an open-ended exemption.
for path in template.phtml template.inc template.html template.htm template.tpl template template.json template.lock template.neon template.xml template.yml template.mjs; do
    for preamble in html bom long echo; do
        php -r '$prefix=match($argv[2]){"bom"=>"\xEF\xBB\xBF<div>Preview</div>","long"=>str_repeat(" ",1024)."<div>Preview</div>",default=>"<div>Preview</div>"};file_put_contents($argv[1],$prefix.($argv[2]==="echo"?"<?= 1;":"<?php function ran_branch_template_probe(): int { return \"invalid\"; }"));' "$fixture/$path" "$preamble"
        if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
        grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
        rm "$fixture/$path"
    done
done
# PHP short tags execute when enabled, so discovery must not depend on the invoking ini.
printf '<? echo "ran-short-tag-executed"; ?>' > "$fixture/short-tag.phtml"
test "$(php -d short_open_tag=1 "$fixture/short-tag.phtml")" = ran-short-tag-executed
rm "$fixture/short-tag.phtml"
for path in short-tag.phtml short-tag.inc short-tag; do
    printf '<div>Preview</div><? echo "ran-short-tag-executed"; ?>' > "$fixture/$path"
    for setting in 0 1; do
        if php -d "short_open_tag=$setting" "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
        grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
    done
    rm "$fixture/$path"
done
printf '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><example/>' > "$fixture/declaration.xml"
php "$root/tests/analysis-coverage.php" "$fixture"
for source in '<?xmlfoo echo "invalid"; ?>' '<?xml version="1.0"?><example/><? echo "invalid"; ?>'; do
    printf '%s' "$source" > "$fixture/declaration.xml"
    if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
    grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
done
rm "$fixture/declaration.xml"
printf 'Example: <div>Preview</div><?php echo 1;\n' > "$fixture/example.md"
php "$root/tests/analysis-coverage.php" "$fixture"
rm "$fixture/example.md"
# The actual Bash declaration makes embedded fixture text inert; the suffix alone cannot do so.
printf '#!/usr/bin/env bash\nprintf "<div><?php echo 1;"\n' > "$fixture/example.sh"
php "$root/tests/analysis-coverage.php" "$fixture"
sed_in_place '1d' "$fixture/example.sh"
if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
printf '#!/usr/bin/env bash\n<?php echo 1;\n' > "$fixture/example.sh"
if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
rm "$fixture/example.sh"

# Raising the target hides a real PHP 8.4 function from PHPStan; the independent guard must reject it.
printf '<?php\nfunction ran_branch_floor_probe(string $value): string { return mb_trim($value); }\n' > "$fixture/floor-probe.php"
for profile in phpstan.neon phpstan-maintained.neon; do
    [[ "$profile" == phpstan.neon ]] && analysis_command=analyze:production || analysis_command=analyze:maintained
    if analyze > "$fixture/floor.json" 2> "$fixture/floor.log"; then exit 1; fi
    grep -q 'function.notFound' "$fixture/floor.json"
    sed_in_place 's/phpVersion: 80300/phpVersion: 80400/' "$fixture/$profile"
    analyze > "$fixture/floor-raised.json" 2> "$fixture/floor-raised.log"
    args=(); [[ "$profile" == phpstan-maintained.neon ]] && args=(--maintained)
    if php "$root/tests/analysis-coverage.php" "$fixture" ${args[@]+"${args[@]}"} > "$fixture/guard.log" 2>&1; then exit 1; fi
    grep -q 'Review inclusive analysis scope' "$fixture/guard.log"
    cp "$root/$profile" "$fixture/$profile"
done
analysis_command=analyze:production
rm "$fixture/floor-probe.php"
# Explicit role exemptions exclude only repository-root development directories.
mkdir "$fixture/tests" "$fixture/scripts"
printf '<?php\n' > "$fixture/tests/development.php"
printf '<?php\n' > "$fixture/scripts/development.php"
php "$root/tests/analysis-coverage.php" "$fixture"
printf '\tstubFiles:\n\t\t- src/Runtime/BranchDeploymentRunner.php\n' >> "$fixture/phpstan.neon"
if php "$root/tests/analysis-coverage.php" "$fixture" > "$fixture/guard.log" 2>&1; then
    echo 'Production source reclassified as stub escaped effective selection.' >&2; exit 1
fi
grep -q 'Effective PHPStan selection differs' "$fixture/guard.log"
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
if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
rm "$fixture/archive-outside"
printf 'PK\003\004<div><?php function ran_branch_fake_archive(): int { return "invalid"; }' > "$fixture/tests/build/fake-archive.tpl"
if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
rm "$fixture/tests/build/fake-archive.tpl"
printf '<div><? echo "invalid"; ?>' > "$fixture/tests/short-tag.tpl"
if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
rm "$fixture/tests/short-tag.tpl"
for path in tests/preview.tpl scripts/preview tests/build-neighbour/preview.tpl tests/build/preview.tpl tests/preview.sh; do
    mkdir -p "$(dirname "$fixture/$path")"
    printf '<div>Preview</div><?php function ran_branch_template_probe(): int { return "invalid"; }' > "$fixture/$path"
    if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
    grep -q 'PHP outside lowercase .php' "$fixture/guard.log"
    rm "$fixture/$path"
done
analyze > "$fixture/maintained-clean.json" 2> "$fixture/maintained-clean.log" || {
    cat "$fixture/maintained-clean.log" "$fixture/maintained-clean.json" >&2; exit 1;
}
for path in tests/new-contract.php scripts/new-tool.php root-contract.php tests/build/new-contract.php; do
    printf '<?php\nran_branch_maintained_probe_missing();\n' > "$fixture/$path"
    php "$root/tests/analysis-coverage.php" "$fixture" --maintained
    status=0
    analyze > "$fixture/maintained-invalid.json" 2> "$fixture/maintained-invalid.log" || status=$?
    test "$status" -eq 1
    php -r '$r=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);foreach($r["files"][realpath($argv[2])]["messages"]??[] as $m){if(($m["identifier"]??"")==="function.notFound"&&str_contains($m["message"],"ran_branch_maintained_probe_missing")){exit(0);}}exit(1);' "$fixture/maintained-invalid.json" "$fixture/$path"
    rm "$fixture/$path"
done
# The locked internal-tool exception must not cover a neighbouring API call.
printf '<?php\n(new PHPStan\\DependencyInjection\\NeonAdapter(array()))->load("missing");\n' > "$fixture/tests/outside-exception.php"
status=0
analyze > "$fixture/outside.json" 2> "$fixture/outside.log" || status=$?
if [[ "$status" -ne 1 ]]; then cat "$fixture/outside.log" "$fixture/outside.json" >&2; exit 1; fi
php -r '$r=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);foreach($r["files"][realpath($argv[2])]["messages"]??[] as $m){if(($m["identifier"]??"")==="phpstanApi.constructor"){exit(0);}}exit(1);' "$fixture/outside.json" "$fixture/tests/outside-exception.php" || { cat "$fixture/outside.log" "$fixture/outside.json" >&2; exit 1; }
rm "$fixture/tests/outside-exception.php"
for directive in '@phpstan-ignore-next-line' '@PHPSTAN-IGNORE phpstanApi.constructor'; do
    printf '<?php\n// %s\n' "$directive" > "$fixture/tests/unreviewed.php"
    if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
    grep -q 'Review new or changed analysis exemptions' "$fixture/guard.log"
    rm "$fixture/tests/unreviewed.php"
done
# An unchanged reason cannot be moved onto another occurrence in the same file.
coverage_original="$(cat "$fixture/tests/analysis-coverage.php")"
php -r '$p=$argv[1];$s=file_get_contents($p);$s=str_replace("// @phpstan-ignore phpstanApi.method (Use the locked CLI exclusion predicate rather than an approximation.)\n", "// @phpstan-ignore phpstanApi.method (Use the locked CLI exclusion predicate rather than an approximation.)\n\t(new PHPStan\\DependencyInjection\\NeonAdapter(array()))->load(null);\n",$s);file_put_contents($p,$s);' "$fixture/tests/analysis-coverage.php"
if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
grep -q 'Review new or changed analysis exemptions' "$fixture/guard.log"
printf '%s\n' "$coverage_original" > "$fixture/tests/analysis-coverage.php"
for change in level exclusion ignore; do
    cp "$root/phpstan-maintained.neon" "$fixture/phpstan-maintained.neon"
    case "$change" in
        level) sed_in_place 's/level: 8/level: 7/' "$fixture/phpstan-maintained.neon" ;;
        exclusion) printf '\t\t\t- tests/*\n' >> "$fixture/phpstan-maintained.neon" ;;
        ignore) printf '\tignoreErrors: []\n' >> "$fixture/phpstan-maintained.neon" ;;
    esac
    if php "$root/tests/analysis-coverage.php" "$fixture" --maintained > "$fixture/guard.log" 2>&1; then exit 1; fi
    grep -q 'Review inclusive analysis scope' "$fixture/guard.log"
done
echo 'Maintained root, test/script discovery, minimum level and exact internal-API exemption controls passed.'
completed=1
