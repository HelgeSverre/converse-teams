<?php

declare(strict_types=1);

arch()->preset()->php();

arch()->preset()->security();

arch('it does not leave debugging helpers behind')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'var_dump'])
    ->each->not->toBeUsed();

arch('the package source declares strict types')
    ->expect('HelgeSverre\ConverseTeams')
    ->toUseStrictTypes();

arch('the package does not call env() outside of the config files')
    ->expect('HelgeSverre\ConverseTeams')
    ->not->toUse('env');

arch('nothing in the package is final')
    ->expect('HelgeSverre\ConverseTeams')
    ->not->toBeFinal();
