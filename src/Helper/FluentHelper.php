<?php

namespace S2Hub\AutoTranslate\Helper;

use InvalidArgumentException;
use S2Hub\AutoTranslate\Extension\AutoTranslate;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Config_ForClass;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use TractorCow\Fluent\Extension\FluentExtension;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

class FluentHelper
{
    public static function getFluentClasses(): array
    {
        return ClassInfo::classesWithExtension(FluentExtension::class, DataObject::class);
    }

    /**
     * Inject AutoTranslate's internal localisation fields into translate config.
     * Quite a hack, as translate overrules all other settings in fluent
     * @param string $className
     * @return void
     */
    public static function fixAutoTranslateLocalisedFields(string $className)
    {
        /** @var Config_ForClass $classConfig */
        $classConfig = Injector::inst()->get($className, true)::config();
        $classExtensions = $classConfig->uninherited('extensions');
        $hasAutoTranslate = is_array($classExtensions) && in_array(AutoTranslate::class, $classExtensions, true);
        if (!$hasAutoTranslate) {
            return;
        }
        $translatedValues = $classConfig->get('translate');
        $hasTranslateSet = is_array($translatedValues);
        if (!$hasTranslateSet) {
            return;
        }
        foreach (['IsAutoTranslated', 'LastTranslation', 'AutotranslatedSourceVersion'] as $field) {
            if (!in_array($field, $translatedValues, true)) {
                $translatedValues[] = $field;
            }
        }
        $classConfig->set('translate', $translatedValues);
    }


    public static function getTranslatedFieldsForClass(string $className)
    {
        $class = singleton($className);
        if (!$class->hasExtension(FluentExtension::class)) {
            throw new InvalidArgumentException('Class ' . $className . ' does not have FluentExtension');
        }

        $fields = $class->getLocalisedTables();
        $fieldsToTranslate = [];
        foreach ($fields as $fieldArray) {
            $fieldsToTranslate = array_merge($fieldsToTranslate, $fieldArray);
        }

        $ignoredFields = Config::inst()->get($className, 'translate_ignore');

        if ($ignoredFields) {
            $fieldsToTranslate = array_diff($fieldsToTranslate, $ignoredFields);
        }

        return $fieldsToTranslate;
    }

    public static function getLocalisedDataFromDataObject(
        DataObject $dataObject,
        string|null $locale = null,
        bool $reload = true
    ): array
    {
        if ($locale === null) {
            $locale = Locale::getDefault()->Locale;
        }

        $localisedData = ['ID' => $dataObject->ID];
        $fields = self::getTranslatedFieldsForClass($dataObject::class);

        FluentState::singleton()
            ->setLocale($locale)
            ->withState(static function (FluentState $state) use ($fields, $dataObject, $reload, &$localisedData) {
                //reload Dataobject to get the correct values
                if ($reload) {
                    $dataObject = DataObject::get($dataObject->ClassName)->byID($dataObject->ID);
                }
                foreach ($fields as $key => $field) {
                    $value = $dataObject->$field;
                    if ($value !== null) {
                        $localisedData[$field] = $value;
                    }
                }
            });

        if (count($localisedData) === 1 && array_key_exists('ID', $localisedData)) {
            return [];
        }

        return $localisedData;
    }
}
