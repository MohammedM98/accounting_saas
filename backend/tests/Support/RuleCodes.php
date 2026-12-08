<?php

namespace Tests\Support;

/**
 * Every test that proves a rule starts its name with the rule's code (docs/tests.md section 1), so
 * `--filter='R-11'` lists the rule's cases. Read from the files, as Pest names them.
 */
final class RuleCodes
{
    /**
     * The test names of each file (relative to backend/) that do not start with its code (a regex).
     *
     * @param  array<string, string>  $files
     * @return list<string>
     */
    public static function misnamed(array $files): array
    {
        $wrong = [];
        foreach ($files as $file => $code) {
            preg_match_all('/^\s*(?:it|test)\(\s*([\'"])((?:(?!\1)[^\\\\]|\\\\.)*)\1/m', (string) file_get_contents(base_path($file)), $names);
            if ($names[2] === []) {
                $wrong[] = "{$file} has no test";
            }
            foreach ($names[2] as $name) {
                if (preg_match("/^{$code} /", $name) !== 1) {
                    $wrong[] = "{$file}: '{$name}' does not start with {$code}";
                }
            }
        }

        return $wrong;
    }
}
