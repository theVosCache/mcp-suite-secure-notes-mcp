<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use TheVosCache\McpSuite\Common\CommonServiceProvider;
use TheVosCache\McpSuite\Service\ServiceServiceProvider;

return [

    'name' => 'securenotes',

    // A checkout: the git version; the built PHAR: the version `securenotes build` worked out.
    'version' => app('git.version'),

    'env' => 'development',

    // Laravel Zero does not discover package providers: they are listed here.
    'providers' => [
        AppServiceProvider::class,
        CommonServiceProvider::class,
        ServiceServiceProvider::class,
    ],

];
