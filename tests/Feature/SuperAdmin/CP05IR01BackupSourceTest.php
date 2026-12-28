<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Backup\Tasks\Backup\FileSelection;

it('F01 selects only designated recoverable local media and excludes private application files', function () {
    $root = sys_get_temp_dir().'/hrs-source-'.Str::uuid();
    $allowed = [
        'storage/app/public/avatars/avatar.png',
        'storage/app/public/hotel-images/1/room.png',
        'storage/app/public/room-images/1/room.png',
        'storage/app/public/hotel-logos/1/logo.png',
        'storage/app/public/system-logos/logo.png',
    ];
    $prohibited = [
        '.env', '.env.production', '.git/config', '.git/objects/fixture',
        'bootstrap/cache/config.php', 'storage/logs/laravel.log',
        'storage/app/private/hotel-exports/export.json',
        'storage/app/private/Laravel/old.zip',
        'storage/app/private/credentials.json',
        'storage/app/backup-temp/db-dumps/old.sql',
        'database/database.sqlite', 'app/Services/fixture.php',
        'storage/framework/cache/data/fixture',
        'storage/app/public/unrelated/fixture.txt',
        'storage/app/public/.env',
    ];
    try {
        foreach (array_merge($allowed, $prohibited) as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, in_array($file, $allowed, true) ? 'recoverable synthetic media' : 'synthetic prohibited marker');
        }
        $source = config('backup.backup.source.files');
        $map = fn (string $path) => $root.substr($path, strlen(base_path()));
        $selection = FileSelection::create(array_map($map, $source['include']))
            ->excludeFilesFrom(array_map($map, $source['exclude']))
            ->shouldFollowLinks($source['follow_links'])
            ->shouldIgnoreUnreadableDirs($source['ignore_unreadable_directories']);
        $selected = [];
        foreach ($selection->selectedFiles() as $path) {
            if (is_file($path)) {
                $selected[] = substr($path, strlen($root) + 1);
            }
        }
        sort($selected);
        sort($allowed);

        expect($selected)->toBe($allowed)
            ->and($source['follow_links'])->toBeFalse()
            ->and($source['relative_path'])->toBe(base_path())
            ->and(config('backup.backup.source.databases'))->toBe([config('database.default')]);
    } finally {
        File::deleteDirectory($root);
    }
});
