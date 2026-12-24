<?php

use App\Modules\Platform\Console\DeployCommand;

it('leaves the cached config readable by its owner only', function () {
    $path = tempnam(sys_get_temp_dir(), 'cfg');
    chmod($path, 0644);

    DeployCommand::protectConfigCache($path);
    clearstatcache();
    // Windows knows no group or others.
    expect(is_readable($path))->toBeTrue()
        ->and(PHP_OS_FAMILY === 'Windows' ? 0600 : fileperms($path) & 0777)->toBe(0600);
    unlink($path);

    // Not cached: nothing to do, and no error.
    DeployCommand::protectConfigCache($path);
});
