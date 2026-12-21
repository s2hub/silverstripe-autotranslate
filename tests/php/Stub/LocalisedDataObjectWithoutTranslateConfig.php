<?php

declare(strict_types=1);

namespace S2Hub\AutoTranslate\Tests\Stub;

use S2Hub\AutoTranslate\Extension\AutoTranslate;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use TractorCow\Fluent\Extension\FluentExtension;

class LocalisedDataObjectWithoutTranslateConfig extends DataObject implements TestOnly
{
    /**
     * @config
     */
    private static $table_name = 'AutoTranslateTest_NoTranslateConfig';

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
        FluentExtension::class,
        AutoTranslate::class,
    ];
}
