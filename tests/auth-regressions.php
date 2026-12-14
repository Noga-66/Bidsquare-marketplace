<?php
declare(strict_types=1);

runTest('Invalid-account timing sentinel matches the runtime password algorithm and cost', function (): void {
    $sentinel = \BidSquare\Support\InvalidCredentialHash::value();
    $runtimeHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
    check(is_string($runtimeHash), 'The runtime password algorithm is unavailable.');
    $expected = password_get_info($runtimeHash);
    $actual = password_get_info($sentinel);
    check($actual['algoName'] === $expected['algoName'] && $actual['options'] === $expected['options'],
        'Invalid-account verification differs from the runtime password algorithm or cost.');
    check(password_verify(\BidSquare\Services\AuthenticationService::DUMMY_PASSWORD, $sentinel),
        'The timing sentinel is not a valid password hash.');
    check(!password_verify('an unrelated incorrect password', $sentinel), 'An unrelated password matches the sentinel.');
}, $passed, $failed);
