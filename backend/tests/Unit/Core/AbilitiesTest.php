<?php

namespace Tests\Unit\Core\Abilities;

use App\Modules\Core\Abilities;
use InvalidArgumentException;

/*
| config/abilities.php is the one list of abilities and the role matrix (docs/packages/PK-02.md
| section 1). It must stay equal to the table of conventions C5, which is read here from the plan file
| itself, so a change to one without the other fails the build.
*/

/**
 * The C5 table of docs/conventions.md: each role's abilities, in the table's order.
 *
 * @return array<string, list<string>>
 */
function conventionsMatrix(): array
{
    $text = (string) file_get_contents(dirname(__DIR__, 4).'/docs/conventions.md');
    preg_match('/## C5\. Abilities and roles\n(.*?)\n## C6/s', $text, $section);
    $roles = ['owner' => [], 'accountant' => [], 'data_entry' => [], 'viewer' => []];
    foreach (explode("\n", $section[1] ?? '') as $line) {
        $cells = array_map('trim', array_slice(explode('|', $line), 1, -1));
        if (count($cells) !== 5 || ! preg_match_all('/`([a-z-]+\.[a-z-]+)`/', $cells[0], $names)) {
            continue; // the header, the divider, the prose
        }
        foreach (array_keys($roles) as $i => $role) {
            $cell = $cells[$i + 1];
            foreach ($names[1] as $ability) {
                // "yes", empty, or the resources the role holds of this row ("partners, invoices, ... only").
                $listed = preg_match_all('/[a-z-]+/', str_replace('only', '', $cell), $resources) > 0 ? $resources[0] : [];
                if ($cell === 'yes' || ($cell !== '' && in_array(explode('.', $ability)[0], $listed, true))) {
                    $roles[$role][] = $ability;
                }
            }
        }
    }

    return $roles;
}

it('the matrix equals the table of conventions C5', function () {
    $c5 = conventionsMatrix();

    expect(Abilities::all())->toBe($c5['owner'])
        ->and(array_map(fn (string $role) => Abilities::forRole($role), array_keys($c5)))->toBe(array_values($c5))
        ->and(Abilities::roles())->toBe(['owner', 'accountant', 'data_entry', 'viewer'])
        // The counts PK-02-P1-01 confirmed (section 7, point 9).
        ->and(array_map('count', $c5))->toBe(['owner' => 32, 'accountant' => 26, 'data_entry' => 9, 'viewer' => 7])
        ->and(Abilities::forRole('data_entry'))->toContain('invoices.approve', 'vouchers.post')
        ->and(array_intersect(Abilities::forRole('data_entry'), ['vouchers.reverse', 'journal.post', 'periods.lock']))->toBe([]);
});

it('refuses a role that is not one of the four', function () {
    expect(fn () => Abilities::forRole('manager'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Abilities::forRole('owner.0'))->toThrow(InvalidArgumentException::class);
});
