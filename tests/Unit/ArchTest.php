<?php

arch('no debugging helpers left in the code')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

arch('application code uses strict comparisons (===)')
    ->expect('App')
    ->toUseStrictEquality();
