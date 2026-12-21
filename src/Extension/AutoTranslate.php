<?php

namespace S2Hub\AutoTranslate\Extension;

use Exception;
use Helper\DataHelper;
use JsonException;
use S2Hub\CmsPopup\Forms\CmsModalBatchAction;
use S2Hub\AutoTranslate\Handler\AITranslateBatchHandler;
use S2Hub\AutoTranslate\Helper\FluentHelper;
use S2Hub\AutoTranslate\Translator\AITranslationStatus;
use S2Hub\AutoTranslate\Translator\Translatable;
use S2Hub\AutoTranslate\Translator\TranslatableFactory;
use RuntimeException;
use SilverStripe\Admin\SingleRecordAdmin;
use SilverStripe\CMS\Controllers\RootURLController;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Versioned\Versioned;
use TractorCow\Fluent\Extension\FluentExtension;
use TractorCow\Fluent\Extension\FluentVersionedExtension;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\Service\CopyToLocaleService;
use TractorCow\Fluent\State\FluentState;

class AutoTranslate extends Extension
{
    /**
     * @config
     */
    private static $db = [
        'IsAutoTranslated' => 'Boolean',
        'LastTranslation' => 'Datetime',
        'AutotranslatedSourceVersion' => 'Int',
    ];

    /**
     * @config
     */
    private static $only_changed_fields = false;

    /**
     * @config
     */
    private static $field_include = [
        'IsAutoTranslated',
        //LastTranslation timestamp is used in default locale to mark a change; in other locales to remember the time of translation
        'LastTranslation',
        'AutotranslatedSourceVersion',
    ];

    /** @internal not a config property */
    private static ?Translatable $translator = null;

    /**
     * Add AutoTranslate's internal fields to the translate config so they are localised per locale.
     *
     * @param string $class Class name
     * @param string $extension Extension class name
     * @param array $args Extension arguments
     * @return array Additional config to apply
     */
    public static function get_extra_config($class, $extension, $args)
    {
        // Only add translate config if the class already has translate config
        $config = [];

        // Check if translate config exists
        if (class_exists($class) && $class !== DataObject::class) {
            $existingConfig = \SilverStripe\Core\Config\Config::inst()->get($class, 'translate', \SilverStripe\Core\Config\Config::EXCLUDE_EXTRA_SOURCES);
            if (is_array($existingConfig)) {
                $translateFields = $existingConfig;
                if (!in_array('IsAutoTranslated', $translateFields, true)) {
                    $translateFields[] = 'IsAutoTranslated';
                }
                foreach (['LastTranslation', 'AutotranslatedSourceVersion'] as $field) {
                    if (!in_array($field, $translateFields, true)) {
                        $translateFields[] = $field;
                    }
                }
                $config['translate'] = $translateFields;
            }
        }

        return $config;
    }

    public function canTranslate(): bool
    {
        return $this->hasDefaultLocale() && $this->getOwner()->canEdit();
    }


    public function onBeforeWrite()
    {
        if ($this->getOwner()->Locale && $this->hasDefaultLocale() && $this->getOwner()->isChanged()) {
            $this->getOwner()->LastTranslation = DBDatetime::now()->getValue();
        }
    }

    public function updateCMSFields(FieldList $fields): void
    {
        $fields->removeByName('LastTranslation');
        $fields->removeByName('AutotranslatedSourceVersion');
        if ($this->hasDefaultLocale()) {
            $fields->removeByName('IsAutoTranslated');
        }

        if (!$this->hasDefaultLocale()) {
            $isAutoTranslated = $fields->dataFieldByName('IsAutoTranslated');
            if (!$isAutoTranslated) {
                $isAutoTranslated = CheckboxField::create('IsAutoTranslated');
            }

            if ($this->getOwner()->LastTranslation) {
                $lastTranslation = DBDateTime::create()->setValue($this->getOwner()->LastTranslation);
                $isAutoTranslated->setTitle($this->getOwner()->fieldLabel('IsAutoTranslated') . '; Last Translation: ' . $lastTranslation->Nice());
                $fields->insertAfter('Title', $isAutoTranslated);
            }
        }
    }

    public function updateCMSActions(FieldList $actions)
    {
        if (!$this->getOwner()->canTranslate()) {
            return;
        }

        if (Controller::curr() instanceof SingleRecordAdmin && !$this->getOwner()->hasMethod('getAllCMSActions')) {
            return; //quick fix for https://github.com/s2hub/silverstripe-autotranslate/issues/6
        }

        $buttonTitle = _t(
            self::class . '.TRANSLATE_MODAL_TITLE',
            'Auto Translate'
        );

        $owner = $this->getOwner();
        $translateAction = CmsModalBatchAction::forHandler(
            AITranslateBatchHandler::class,
            ['ClassName' => $owner->ClassName, 'ID' => $owner->ID],
            $buttonTitle
        )
            ->setModalTitle($buttonTitle . ': ' . $owner->getTitle())
            ->setButtonIcon('font-icon-translatable')
            ->setSubmitLabel(_t(self::class . '.START_TRANSLATION', 'Start Translation'))
            ->setBaseQueue([
                [
                    'id' => $owner->ID,
                    'title' => $owner->getTitle(),
                    'className' => $owner->ClassName,
                ],
            ]);

        $actions->push($translateAction);
    }

    /**
     * @throws RuntimeException
     * @throws JsonException
     */
    public function autoTranslate(
        bool $doPublish = false,
        bool $forceTranslation = false,
        array $limit_locales = [],
        bool $includeOwned = false,
        ?bool $onlyChangedFields = null
    ): AITranslationStatus {
        $onlyChangedFields ??= (bool)Config::inst()->get(self::class, 'only_changed_fields');

        $this->checkIfAutoTranslateFieldsAreTranslatable();
        $status = AITranslationStatus::create($this->getOwner());

        /** @var DataObject $owner */
        $owner = $this->getOwner();
        if (!$this->hasDefaultLocale()) {
            return $status->setStatus(AITranslationStatus::STATUS_ERROR)->setMessage(AITranslationStatus::ERRORMSG_NOTDEFAULTLOCALE);
        }

        $this->localiseInDefaultLocale();

        $sourceVersion = $this->getCurrentSourceVersion();
        $data = $this->getTranslatableFields();

        $translator = self::getTranslator();

        $locales = Locale::get()->exclude(['Locale' => Locale::getDefault()->Locale]);
        if ($limit_locales !== []) {
            $locales = $locales->filter(['Locale' => $limit_locales]);
        }

        foreach ($locales as $locale) {
            $status = FluentState::singleton()
                ->withState(function (FluentState $state) use (
                    $locale,
                    $translator,
                    $status,
                    $data,
                    $doPublish,
                    $forceTranslation,
                    $onlyChangedFields,
                    $sourceVersion
                ) {
                    $state->setLocale($locale->Locale);
                    return Versioned::withVersionedMode(function () use (
                        $locale,
                        $translator,
                        $status,
                        $data,
                        $doPublish,
                        $forceTranslation,
                        $onlyChangedFields,
                        $sourceVersion
                    ) {
                        Versioned::set_reading_mode('Stage.' . Versioned::DRAFT);
                        return $this->performTranslation(
                            $translator,
                            $status,
                            $locale,
                            $data,
                            $doPublish,
                            $forceTranslation,
                            $onlyChangedFields,
                            $sourceVersion
                        );
                    });
                });
        }

        if ($includeOwned) {
            $this->translateOwnedObjects($status, $doPublish, $forceTranslation, $limit_locales, $onlyChangedFields);
        }

        $status->aggregateStatus();
        return $status;
    }

    /**
     * Iterate all transitively owned DataObjects (e.g. ElementalArea → BaseElements,
     * Links, media records) and run autoTranslate() on each that has the extension.
     * Per-locale statuses from each owned object are merged into the parent $status.
     */
    private function translateOwnedObjects(
        AITranslationStatus $status,
        bool $doPublish,
        bool $forceTranslation,
        array $limit_locales,
        bool $onlyChangedFields
    ): void {
        $ownedObjects = $this->getOwner()->findRelatedObjects('owns', true);
        foreach ($ownedObjects as $ownedObject) {
            if (!$ownedObject->hasExtension(AutoTranslate::class)) {
                continue;
            }
            if (!$ownedObject->hasMethod('autoTranslate')) {
                continue;
            }

            $ownedStatus = $ownedObject->autoTranslate(
                $doPublish,
                $forceTranslation,
                $limit_locales,
                false,
                $onlyChangedFields
            );
            $status->mergeOwnedStatus($ownedStatus);
        }
    }


    /**
     * get all fields that are translatable
     * @param string|null $locale locale to read the values from; defaults to the record's locale
     * @param DataObject|null $record Optional historical record to read instead of the current owner
     * @return array<string, mixed>
     */
    public function getTranslatableFields(?string $locale = null, ?DataObject $record = null): array
    {
        $record ??= $this->getOwner();
        $fields = FluentHelper::getLocalisedDataFromDataObject(
            $record,
            $locale ?? $record->Locale,
            $record === $this->getOwner()
        );
        if (array_key_exists('ID', $fields)) {
            unset($fields['ID']);
        }

        if (array_key_exists('LastTranslation', $fields)) {
            unset($fields['LastTranslation']);
        }

        unset($fields['IsAutoTranslated']);
        unset($fields['AutotranslatedSourceVersion']);

        if ($this->isHomepageURLSegment($fields['URLSegment'] ?? null)) {
            unset($fields['URLSegment']);
        }

        return $fields;
    }

    /**
     * The homepage is resolved by its URLSegment (see RootURLController::get_homepage_link()),
     * so translating it would break the homepage in the target locale.
     */
    private function isHomepageURLSegment(mixed $urlSegment): bool
    {
        return is_string($urlSegment)
            && class_exists(RootURLController::class)
            && $urlSegment === RootURLController::get_homepage_link();
    }

    public function hasDefaultLocale(): bool
    {
        return $this->getOwner()->Locale === Locale::getDefault()->Locale;
    }

    /**
     * Check if the required fields are configured as translated fields
     * @return void
     * @throws RuntimeException
     */
    public function checkIfAutoTranslateFieldsAreTranslatable()
    {
        if (!$this->getOwner()->hasExtension(FluentExtension::class)) {
            throw new RuntimeException($this->getOwner()->ClassName . ' does not have FluentExtension');
        }

        foreach (['IsAutoTranslated', 'LastTranslation', 'AutotranslatedSourceVersion'] as $field) {
            $isLocalised = false;
            foreach ($this->getOwner()->getLocalisedTables() as $localisedTable) {
                if (in_array($field, $localisedTable)) {
                    $isLocalised = true;
                }
            }

            if (!$isLocalised) {
                throw new RuntimeException($this->getOwner()->ClassName . ' does not have ' . $field . ' as translatable field');
            }
        }
    }

    /**
     * When this module is added to an existing project, the LastTranslation field is not set for existing objects.
     * If not set, the object will be translated all the time, as LastEdited is not localised.
     *
     * @return DataObject
     */
    public function fixLastTranslationForDefaultLocale(): DataObject
    {
        $owner = $this->getOwner();
        if ($this->hasDefaultLocale() && $owner->LastTranslation === null) {
            $owner->LastTranslation = $owner->LastEdited;
            $owner->write();
            if ($owner->hasExtension(Versioned::class) && $owner->isPublished()) {
                /** @var Versioned|DataObject $owner */
                $owner->publishSingle();
            }
        }

        return $owner;
    }

    private function performTranslation(
        Translatable $translator,
        AITranslationStatus $status,
        Locale $locale,
        array $data,
        bool $doPublish = false,
        bool $forceTranslation = false,
        bool $onlyChangedFields = false,
        ?int $sourceVersion = null
    ): AITranslationStatus {
        $owner = $this->getOwner();
        $existsInLocale = $owner->existsInLocale($locale->Locale);

        try {
            //get translated dataobject
            /** @var DataObject $translatedObject */
            $translatedObject = $this->findOrCreateTranslatedObject($locale->Locale);
        } catch (Exception $e) {
            $status->addLocale($locale->Locale, AITranslationStatus::STATUS_ERROR . ': ' . $e->getMessage());
            return $status;
        }

        $isUntranslatedCopy = $existsInLocale
            && !$translatedObject->IsAutoTranslated
            && $this->isUntranslatedCopy($locale->Locale, $data);

        //if translated do is newer than original, do not translate. It is already translated
        if ($existsInLocale && !$isUntranslatedCopy && $translatedObject->LastTranslation > $owner->LastTranslation && !$forceTranslation) {
            $status->addLocale($locale->Locale, AITranslationStatus::STATUS_ALREADYTRANSLATED);
            return $status;
        }

        //if translated do is not set to auto translate, do not translate as it was edited manually
        if ($existsInLocale && !$isUntranslatedCopy && !$translatedObject->IsAutoTranslated) {
            $status->addLocale($locale->Locale, AITranslationStatus::STATUS_NOTAUTOTRANSLATED);
            return $status;
        }

        $needsFieldDiff = !$forceTranslation && (
            $onlyChangedFields || array_key_exists('URLSegment', $data)
        );
        $changedFields = $needsFieldDiff && !$isUntranslatedCopy
            ? $this->getChangedTranslatableFields($data, $translatedObject, $existsInLocale)
            : $data;
        $dataToTranslate = $onlyChangedFields && !$forceTranslation && $existsInLocale && !$isUntranslatedCopy
            ? $changedFields
            : $data;

        // URL segments are refreshed only when the source segment changed since this locale's last translation.
        if ($existsInLocale && !$isUntranslatedCopy && !$forceTranslation && array_key_exists('URLSegment', $dataToTranslate)
            && !array_key_exists('URLSegment', $changedFields)
        ) {
            unset($dataToTranslate['URLSegment']);
        }

        $fieldsToClear = [];
        foreach ($dataToTranslate as $field => $value) {
            if ($value === null) {
                $fieldsToClear[] = $field;
                unset($dataToTranslate[$field]);
            }
        }

        if ($dataToTranslate !== []) {
            $json = json_encode($dataToTranslate, JSON_THROW_ON_ERROR);
            $translatedDataOrig = $translator->translate(
                $json,
                Locale::getDefault()->Locale,
                $locale->Locale
            );
            $sanitisedData = DataHelper::extractJson($translatedDataOrig);
            $translatedData = json_decode($sanitisedData, true);

            if (!$translatedData) {
                $status->addLocale($locale->Locale, AITranslationStatus::STATUS_ERROR_DIDNOTTRANSLATE);
                $status->setAiResponse($translatedDataOrig);
                return $status;
            }

            if (!is_array($translatedData)) {
                $status->addLocale($locale->Locale, AITranslationStatus::STATUS_ERROR);
                $status->setSource($json);
                $status->setAiResponse($translatedDataOrig);
                $status->setData($translatedData);
                return $status;
            }

            $missingFields = array_diff(array_keys($dataToTranslate), array_keys($translatedData));
            if ($missingFields !== []) {
                $status->addLocale($locale->Locale, AITranslationStatus::STATUS_ERROR_DIDNOTTRANSLATE);
                $status->setSource($json);
                $status->setAiResponse($translatedDataOrig);
                $status->setData($translatedData);
                return $status;
            }

            $translatedObject->update($translatedData);
        }

        foreach ($fieldsToClear as $field) {
            $translatedObject->$field = null;
        }

        $translatedObject->IsAutoTranslated = true;
        $translatedObject->LastTranslation = DBDatetime::now()->getValue();
        $translatedObject->AutotranslatedSourceVersion = $sourceVersion;

        try {
            $translatedObject->write(false, false, false, false, true);
        } catch (Exception $e) {
            $status->addLocale($locale->Locale, AITranslationStatus::STATUS_ERROR . ': ' . $e->getMessage());
            return $status;
        }

        $isPublishableObject = $translatedObject->hasExtension(Versioned::class) && $owner->hasExtension(FluentVersionedExtension::class);
        $ownerIsPublished = $isPublishableObject && $owner->isPublishedInLocale($owner->Locale);

        if ($doPublish && $isPublishableObject && $ownerIsPublished) {
            /** @var Versioned|DataObject $translatedObject */
            $translatedObject->publishSingle();
            $status->addLocale($locale->Locale, AITranslationStatus::STATUS_PUBLISHED);
        } else {
            $status->addLocale($locale->Locale, AITranslationStatus::STATUS_TRANSLATED);
        }

        return $status;
    }

    /**
     * Compare the current source fields with the source version used for this locale's last translation.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function getChangedTranslatableFields(array $data, DataObject $translatedObject, bool $existsInLocale): array
    {
        $owner = $this->getOwner();
        if (!$existsInLocale || !$owner->hasExtension(Versioned::class)) {
            return $data;
        }

        $sourceVersion = $this->getBaselineSourceVersion($translatedObject);
        if ($sourceVersion === null) {
            return $data;
        }

        $previousData = $this->getTranslatableDataAtSourceVersion($sourceVersion);
        if ($previousData === null) {
            return $data;
        }

        $changedFields = [];
        foreach ($data as $field => $value) {
            if (!array_key_exists($field, $previousData) || !$this->fieldValuesAreEqual($previousData[$field], $value)) {
                $changedFields[$field] = $value;
            }
        }

        foreach ($previousData as $field => $value) {
            if (!array_key_exists($field, $data)) {
                $changedFields[$field] = null;
            }
        }

        return $changedFields;
    }

    private function getCurrentSourceVersion(): ?int
    {
        $owner = $this->getOwner();
        if (!$owner->hasExtension(Versioned::class)) {
            return null;
        }

        return FluentState::singleton()->withState(function (FluentState $state) use ($owner): ?int {
            $state->setLocale(Locale::getDefault()->Locale);

            return Versioned::withVersionedMode(static fn(): ?int => Versioned::get_versionnumber_by_stage(
                $owner->ClassName,
                Versioned::DRAFT,
                (int)$owner->ID,
                false
            ));
        });
    }

    private function fieldValuesAreEqual(mixed $left, mixed $right): bool
    {
        if (is_scalar($left) && is_scalar($right)) {
            return (string)$left === (string)$right;
        }

        return $left === $right;
    }

    private function getBaselineSourceVersion(DataObject $translatedObject): ?int
    {
        $version = (int)$translatedObject->AutotranslatedSourceVersion;
        if ($version > 0) {
            return $version;
        }

        $lastTranslation = strtotime((string)$translatedObject->LastTranslation);
        if ($lastTranslation === false) {
            return null;
        }

        $owner = $this->getOwner();
        return FluentState::singleton()->withState(function (FluentState $state) use ($owner, $lastTranslation): ?int {
            $state->setLocale(Locale::getDefault()->Locale);

            return Versioned::withVersionedMode(function () use ($owner, $lastTranslation): ?int {
                $baselineVersion = null;
                $versions = Versioned::get_all_versions($owner->ClassName, (int)$owner->ID)
                    ->sort('LastEdited', 'ASC');

                foreach ($versions as $version) {
                    $lastEdited = strtotime((string)$version->LastEdited);
                    if ($lastEdited !== false && $lastEdited < $lastTranslation) {
                        $baselineVersion = (int)$version->Version;
                    }
                }

                return $baselineVersion;
            });
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getTranslatableDataAtSourceVersion(int $version): ?array
    {
        $owner = $this->getOwner();
        return FluentState::singleton()->withState(function (FluentState $state) use ($owner, $version): ?array {
            $state->setLocale(Locale::getDefault()->Locale);

            return Versioned::withVersionedMode(function () use ($owner, $version): ?array {
                $sourceRecord = Versioned::get_version($owner->ClassName, (int)$owner->ID, $version);
                if (!$sourceRecord instanceof DataObject) {
                    return null;
                }

                return $this->getTranslatableFields(Locale::getDefault()->Locale, $sourceRecord);
            });
        });
    }

    /**
     * Records that existed before Fluent was added to their class have no
     * localisation in the default locale; their texts only live in the base
     * table. Fluent writes every localised write to the base table as well, so
     * the first translation would overwrite the source texts with the target
     * language. And as long as the record is not published in the default
     * locale, its translations are never published.
     *
     * Localise the record in the default locale before anything is written to
     * the target locales: in draft from the draft values and, if the record is
     * published, in live from the live values, so unpublished changes stay
     * unpublished.
     */
    private function localiseInDefaultLocale(): void
    {
        $owner = $this->getOwner();
        $locale = $owner->Locale;

        FluentState::singleton()->withState(function (FluentState $state) use ($owner, $locale) {
            $state->setLocale($locale);

            if (!$owner->hasExtension(FluentVersionedExtension::class)) {
                if (!$owner->existsInLocale($locale)) {
                    $record = DataObject::get($owner->ClassName)->byID($owner->ID);
                    $record->forceChange();
                    $record->write();
                }
                return;
            }

            Versioned::withVersionedMode(function () use ($owner, $locale) {
                $class = $owner->ClassName;
                $isPublished = Versioned::get_by_stage($class, Versioned::LIVE)->byID($owner->ID) !== null;

                // Load the draft values before anything is written.
                $draft = null;
                if (!$owner->isDraftedInLocale($locale)) {
                    // Once the record has been written in another locale, the
                    // draft base table holds that locale's texts. The live base
                    // table is only touched by publishing and still holds the source.
                    $draft = $isPublished && $this->isDraftedInOtherLocale($locale)
                        ? Versioned::get_by_stage($class, Versioned::LIVE)->byID($owner->ID)
                        : Versioned::get_by_stage($class, Versioned::DRAFT)->byID($owner->ID);
                }

                if ($isPublished && !$owner->isPublishedInLocale($locale)) {
                    // Writing to live writes the draft localisation as well, so
                    // the draft is written again afterwards to keep unpublished changes.
                    $draft ??= Versioned::get_by_stage($class, Versioned::DRAFT)->byID($owner->ID);
                    $live = Versioned::get_by_stage($class, Versioned::LIVE)->byID($owner->ID);
                    $live->forceChange();
                    $live->writeToStage(Versioned::LIVE);
                }

                if ($draft) {
                    $draft->forceChange();
                    $draft->writeToStage(Versioned::DRAFT);
                }
            });
        });
    }

    private function isDraftedInOtherLocale(string $defaultLocale): bool
    {
        foreach (Locale::get()->exclude('Locale', $defaultLocale) as $locale) {
            if ($this->getOwner()->isDraftedInLocale($locale->Locale)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A localisation that still holds exactly the values of the default locale
     * was not edited by anyone. Fluent creates such copies when a record is
     * written or published in a locale it does not exist in yet, e.g. when
     * userforms publishes its fields together with a translated form. The copy
     * starts with IsAutoTranslated = false, so without this check it would be
     * taken for a manual translation and never be translated.
     */
    private function isUntranslatedCopy(string $locale, array $defaultData): bool
    {
        return $this->getTranslatableFields($locale) === $defaultData;
    }

    public static function getTranslator(): Translatable
    {
        if (!self::$translator instanceof Translatable) {
            self::$translator = self::getDefaultTranslator();
        }

        return self::$translator;
    }

    public static function setTranslator(Translatable $translator): void
    {
        self::$translator = $translator;
    }

    /**
     * Fallback if no translator is set. Use ChatGPT for now
     *
     * @return Translatable
     * @throws RuntimeException
     */
    public static function getDefaultTranslator(): Translatable
    {
        return TranslatableFactory::getInstance();
    }

    /**
     * @throws RuntimeException
     */
    private function findOrCreateTranslatedObject(string $locale): DataObject
    {
        $owner = $this->getOwner();
        $obj = DataObject::get($owner->ClassName)->byID($owner->ID);

        if ($obj) {
            return $obj;
        }
        //no object, are we in live and stage exists?

        //get from stage...
        return Versioned::withVersionedMode(function () use ($owner, $locale) {
            Versioned::set_reading_mode('Stage.' . Versioned::DRAFT);
            $obj = DataObject::get($owner->ClassName)->byID($owner->ID);

            if ($obj) {
                return $obj;
            }
            //we need to translate the object...
            CopyToLocaleService::singleton()->copyToLocale($owner->ClassName, $owner->ID, $owner->Locale, $locale);

            $obj = DataObject::get($owner->ClassName)->byID($owner->ID);
            if (!$obj) {
                throw new RuntimeException('Unable to find ' . $owner->ClassName . ' #' . $owner->ID . ' in locale ' . $locale);
            }
            return $obj;
        });
    }
}
