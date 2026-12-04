<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$notify = new Notify(new Store(), new Http(), new Logger('preview'));

foreach ($notify->samples() as $i => $sample) {
    echo "--- contoh ", $i + 1, " (", Str::len($sample), " char) ---\n";
    echo strip_tags(str_replace('<code>', '`', str_replace('</code>', '`', $sample))), "\n\n";
}
