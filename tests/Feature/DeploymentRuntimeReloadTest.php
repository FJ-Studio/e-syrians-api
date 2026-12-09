<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('gracefully reloads Horizon before Octane from the application root', function (bool $explicitPhp): void {
    $environment = [
        'FORGE_PHP' => $explicitPhp ? base_path('tests/Fixtures/deploy/php') : false,
        'PATH' => base_path('tests/Fixtures/deploy').PATH_SEPARATOR.getenv('PATH'),
        'DEPLOY_TEST_FAIL_COMMAND' => false,
    ];
    $process = new Process(['bash', base_path('scripts/deploy/reload-runtime.sh')], sys_get_temp_dir(), $environment);
    $process->run();
    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe(base_path()."|artisan|horizon:terminate|--no-interaction\n".base_path()."|artisan|octane:reload|--no-interaction\n");
})->with([true, false]);

it('reports a failed reload and does not continue after a Horizon failure', function (string $failure): void {
    $process = new Process(['bash', base_path('scripts/deploy/reload-runtime.sh')], sys_get_temp_dir(), [
        'FORGE_PHP' => base_path('tests/Fixtures/deploy/php'), 'DEPLOY_TEST_FAIL_COMMAND' => $failure,
    ]);
    $process->run();
    expect($process->getExitCode())->toBe(17)
        ->and($process->getOutput())->toContain('|artisan|horizon:terminate|--no-interaction');
    if ($failure === 'horizon:terminate') {
        expect($process->getOutput())->not->toContain('octane:reload');
    } else {
        expect($process->getOutput())->toContain('|artisan|octane:reload|--no-interaction');
    }
})->with(['horizon:terminate', 'octane:reload']);
