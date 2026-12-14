<?php

declare(strict_types=1);

namespace Amber\Tests\Unit;

use Unity\Testing\UnityAbsent;

/*
 * Amber with no Unity: switched off, or on with its kill switch set, as it
 * is for a moment in every deploy of Unity. Amber logs through Unity's
 * HasLogger, so none of its classes that do can be loaded then, and its main
 * file must not reach one. Each case runs in a process of its own.
 */

// No covers(): nothing here runs in this process.

it('starts without Unity', function (bool $admin) {
    $run = UnityAbsent::load(dirname(__DIR__, 2) . '/amber.php', admin: $admin, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([]);
})->with(['a page' => false, 'an admin page' => true]);
