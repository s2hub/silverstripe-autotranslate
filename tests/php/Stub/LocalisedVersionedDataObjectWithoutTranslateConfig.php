<?php

declare(strict_types=1);

namespace S2Hub\AutoTranslate\Tests\Stub;

use S2Hub\AutoTranslate\Extension\AutoTranslate;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use TractorCow\Fluent\Extension\FluentExtension;
use TractorCow\Fluent\Extension\FluentVersionedExtension;

class LocalisedVersionedDataObjectWithoutTranslateConfig extends DataObject implements TestOnly
{
    /**
     * @config
     */
    private static $table_name = 'AutoTranslateTest_VersionedNoTranslateConfig';

    /**
     * @config
     */
    private static $db = [
        'Title' => 'Varchar',
    ];

    /**
     * @config
     */
    private static $extensions = [
        Versioned::class,
        FluentExtension::class,
        FluentVersionedExtension::class,
        AutoTranslate::class,
    ];
}
