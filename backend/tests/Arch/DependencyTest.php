<?php

use Illuminate\Filesystem\Filesystem;
use Tests\Arch\Scan;

/*
| SB-12, SEC-FX-07 and SEC-FX-08: composer.json ignores three advisories (memory exhaustion in openspout's readers)
| because app/ only writes files with openspout. This test keeps that true: an uploaded file is read by our own
| XlsxTextReader (PK-11), never by openspout. Remove all of them once openspout is at a fixed release (PHP 8.4).
*/

/**
 * The files under $folder that name an openspout reader, imported alone, in a group or in full.
 *
 * @return list<string>
 */
function openspoutReaders(string $folder): array
{
    $found = [];
    foreach ((new Filesystem)->allFiles($folder) as $file) {
        if (preg_match('/OpenSpout\\\\+[^;()]*Reader/i', $file->getContents()) === 1) {
            $found[] = $file->getRelativePathname();
        }
    }

    return $found;
}

it('app/ never reads a file with openspout: finds each way to name a reader', function () {
    $folder = sys_get_temp_dir().'/openspout-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->makeDirectory($folder);
    try {
        $files->put("{$folder}/Alone.php", '<?php use OpenSpout\Reader\XLSX\Reader;');
        $files->put("{$folder}/Full.php", '<?php $r = new \OpenSpout\Reader\ODS\Reader();');
        $files->put("{$folder}/Group.php", "<?php use OpenSpout\\{\n    Common\\Entity\\Row,\n    Reader\\XLSX\\Reader,\n};");
        $files->put("{$folder}/Writer.php", '<?php use OpenSpout\Common\Entity\Row; use OpenSpout\Writer\XLSX\Writer; class XlsxTextReader {}');

        expect(collect(openspoutReaders($folder))->sort()->values()->all())->toBe(['Alone.php', 'Full.php', 'Group.php']);
    } finally {
        $files->deleteDirectory($folder);
    }
});

it('app/ never reads a file with openspout: passes on app/', function () {
    expect(openspoutReaders(Scan::backend().'/app'))->toBe([]);
});
