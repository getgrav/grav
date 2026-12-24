<?php

use Codeception\Util\Fixtures;
use Grav\Common\Flex\Types\Pages\PageObject;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexDirectoryConfig;
use Grav\Framework\Flex\FlexObject;
use Grav\Framework\Flex\FlexTranslateConfig;

/**
 * Translated content (Flex Objects 2 phase 5B): fields with `translate: true` hold one value per language in an
 * overlay inside the object's own record.
 */
class FlexTranslateTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;
    /** @var array */
    protected $schemes;
    /** @var string */
    protected $root;
    /** @var array */
    protected $languageState;
    /** @var array */
    protected $configState;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $folder = 'tmp/flex-translate-' . bin2hex(random_bytes(4));
        $this->root = GRAV_ROOT . '/' . $folder;
        mkdir($this->root . '/data', 0775, true);

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $this->schemes = $property->getValue($locator);
        $property->setValue($locator, ['user-data' => ['' => [$folder . '/data']]] + $this->schemes);
        $locator->clearCache();

        $config = $this->grav['config'];
        $this->configState = [
            'system.languages.supported' => $config->get('system.languages.supported'),
            'system.languages.default_lang' => $config->get('system.languages.default_lang'),
            'system.languages.translations_fallback' => $config->get('system.languages.translations_fallback'),
            'system.languages.content_fallback' => $config->get('system.languages.content_fallback'),
        ];
        $language = $this->grav['language'];
        $this->languageState = [$language->getLanguages(), $language->getActive()];

        $this->languages(['en', 'fr', 'de']);

        $this->rows('products', [
            'widget' => [
                'title' => 'Blue Widget',
                'body' => 'A widget',
                'price' => 19,
                'header' => ['subtitle' => 'Small'],
                '_translations' => [
                    'fr' => ['title' => 'Widget bleu'],
                    'de' => ['title' => 'Blaues Widget', 'body' => 'Ein Widget', 'header' => ['subtitle' => 'Klein']],
                ],
            ],
            'gadget' => ['title' => 'Gadget', 'body' => 'A gadget', 'price' => 5],
        ]);
    }

    protected function tearDown(): void
    {
        unset($this->grav['admin']);

        $config = $this->grav['config'];
        foreach ($this->configState as $key => $value) {
            $config->set($key, $value);
        }
        $language = $this->grav['language'];
        $language->setLanguages($this->languageState[0]);
        $property = new ReflectionProperty(Language::class, 'active');
        $property->setValue($language, $this->languageState[1]);
        $language->resetFallbackPageExtensions();

        $locator = $this->grav['locator'];
        $property = new ReflectionProperty($locator, 'schemes');
        $property->setValue($locator, $this->schemes);
        $locator->clearCache();
        TestFolder::delete($this->root);
        parent::tearDown();
    }

    private function languages(array $languages, bool $fallback = true, array $contentFallback = []): void
    {
        $config = $this->grav['config'];
        $config->set('system.languages.supported', $languages);
        $config->set('system.languages.default_lang', $languages[0] ?? null);
        $config->set('system.languages.translations_fallback', $fallback);
        $config->set('system.languages.content_fallback', $contentFallback);

        $language = $this->grav['language'];
        $language->setLanguages($languages);
        $property = new ReflectionProperty(Language::class, 'active');
        $property->setValue($language, false);
        $language->resetFallbackPageExtensions();
    }

    private function rows(string $type, array $rows): void
    {
        foreach ($rows as $key => $row) {
            mkdir($this->root . "/data/{$type}/{$key}", 0775, true);
            file_put_contents($this->root . "/data/{$type}/{$key}/item.json", json_encode($row));
        }
    }

    private function stored(string $type, string $key): array
    {
        return json_decode((string)file_get_contents($this->root . "/data/{$type}/{$key}/item.json"), true);
    }

    private const FIELDS = <<<'YAML'
    title: { type: text, translate: true }
    body: { type: markdown, translate: true }
    header.subtitle: { type: text, translate: true }
    price: { type: number }
    secret: { type: password, translate: true }
    sku: { type: text, index: true, translate: true }

YAML;

    private function directory(string $type = 'products', string $fields = self::FIELDS, string $top = ''): FlexDirectory
    {
        $file = $this->root . "/{$type}.yaml";
        file_put_contents($file, "title: " . ucfirst($type) . "\ntype: flex-objects\n{$top}config:\n  data:\n    storage:\n      class: Grav\\Framework\\Flex\\Storage\\FolderStorage\n      options:\n        folder: 'user-data://{$type}'\nform:\n  fields:\n{$fields}");

        return new FlexDirectory($type, $file, [
            'enabled' => true,
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false], 'render' => ['enabled' => false]]],
        ]);
    }

    /**
     * @return FlexObject
     */
    private function base(FlexDirectory $directory, string $key): FlexObject
    {
        $object = $directory->withContentLanguage('en', static fn(FlexDirectory $d) => $d->getObject($key));
        self::assertInstanceOf(FlexObject::class, $object);
        self::assertFalse($object->isTranslation());

        return $object;
    }

    public function testTheNormaliserListsTranslatableFieldsAndFillsTheSource(): void
    {
        $directory = $this->directory();
        $config = $directory->getTranslateConfig();

        self::assertTrue($directory->isTranslatable());
        self::assertSame('en', $config->getSource());
        self::assertSame(['title', 'body', 'header.subtitle'], $config->getFields(), 'password and index fields are never translatable');
        self::assertSame(['fr', 'de'], $config->getTargetLanguages());
        self::assertSame(['secret' => 'type', 'sku' => 'index'], $directory->getConfig('data.translate.refused'));

        // An explicit source is kept, also when it isn't the default language.
        $directory = $this->directory('manuals', "    title: { type: text, translate: true }\n", "translate:\n  source: de\n");
        self::assertSame('de', $directory->getTranslateConfig()->getSource());

        // Pure normaliser: no translatable field, no `translate` block, as before.
        $plain = FlexDirectoryConfig::normalize('plain', ['form' => ['fields' => ['title' => ['type' => 'text']]]], null, 'en');
        self::assertArrayNotHasKey('translate', $plain['data']);
        $keyed = FlexDirectoryConfig::normalize('keyed', [
            'config' => ['data' => ['storage' => ['class' => 'X', 'options' => ['key' => 'slug']]]],
            'form' => ['fields' => ['slug' => ['type' => 'text', 'translate' => true], 'title' => ['type' => 'text', 'translate' => true]]],
        ], null, 'fr');
        self::assertSame(['source' => 'fr', 'fields' => ['title'], 'refused' => ['slug' => 'key']], $keyed['data']['translate']);
    }

    public function testTranslationResolvesAlongTheFallbackChain(): void
    {
        $base = $this->base($this->directory(), 'widget');

        $fr = $base->getTranslation('fr');
        self::assertInstanceOf(FlexObject::class, $fr);
        self::assertNotSame($base, $fr);
        self::assertTrue($fr->isTranslation());
        self::assertSame('fr', $fr->getLanguage());
        self::assertSame('Widget bleu', $fr->getProperty('title'));
        self::assertSame('A widget', $fr->getProperty('body'), 'a missing value falls back to the source');
        self::assertSame('Small', $fr->getNestedProperty('header.subtitle'));
        self::assertSame(19, $fr->getProperty('price'), 'shared fields are the base values');
        self::assertArrayNotHasKey('_translations', $fr->jsonSerialize(), 'a translated instance has no overlay of its own');
        self::assertSame($base, $fr->getTranslationBase());
        self::assertSame($base, $fr->getTranslation('en'), 'the source language is the base object');
        self::assertSame('Ein Widget', $fr->getTranslation('de')->getProperty('body'));

        // The base keeps its source values and its overlay.
        self::assertSame('en', $base->getLanguage());
        self::assertSame('Blue Widget', $base->getProperty('title'));
        self::assertSame('Widget bleu', $base->getTranslationOverlay('fr')['title']);
        self::assertSame(['title' => 'Widget bleu', 'body' => 'A widget', 'header.subtitle' => 'Small'], $base->getTranslatedValues('fr'));
    }

    public function testContentFallbackLanguagesAreFollowed(): void
    {
        $this->languages(['en', 'fr', 'de'], true, ['fr' => ['de']]);
        $base = $this->base($this->directory(), 'widget');

        self::assertSame(['fr', 'de', 'en'], $base->getFlexDirectory()->getTranslateConfig()->getChain('fr'));
        $fr = $base->getTranslation('fr');
        self::assertSame('Widget bleu', $fr->getProperty('title'));
        self::assertSame('Ein Widget', $fr->getProperty('body'), 'fr falls back to de before the source');
    }

    public function testWithoutFallback(): void
    {
        $directory = $this->directory();
        $widget = $this->base($directory, 'widget');
        $gadget = $this->base($directory, 'gadget');

        self::assertNull($gadget->getTranslation('fr', false), 'no own values and no fallback: no translation');
        self::assertFalse($gadget->hasTranslation('fr'));
        self::assertTrue($gadget->hasTranslation('en'));
        self::assertTrue($widget->hasTranslation('fr'));

        $fr = $widget->getTranslation('fr', false);
        self::assertSame('Widget bleu', $fr->getProperty('title'));
        self::assertSame('A widget', $fr->getProperty('body'), 'without fallback a missing value shows the source value');

        // The site setting decides when the caller doesn't.
        $this->languages(['en', 'fr', 'de'], false);
        $directory = $this->directory();
        self::assertNull($this->base($directory, 'gadget')->getTranslation('fr'));
        self::assertNotNull($this->base($directory, 'gadget')->getTranslation('fr', true));
    }

    public function testLoadingInALanguageFollowsTheSiteFallbackSetting(): void
    {
        // fr would fall back to de, but the site doesn't fall back: a field fr hasn't translated shows the source.
        $this->languages(['en', 'fr', 'de'], false, ['fr' => ['de']]);
        $directory = $this->directory();
        $this->grav['language']->setActive('fr');

        $widget = $directory->getObject('widget');
        self::assertTrue($widget->isTranslation());
        self::assertSame('Widget bleu', $widget->getProperty('title'));
        self::assertSame('A widget', $widget->getProperty('body'), 'no de value in between');

        // An object without French values still loads in French, with the source values, so it can be translated.
        $gadget = $directory->getObject('gadget');
        self::assertTrue($gadget->isTranslation());
        self::assertSame('fr', $gadget->getLanguage());
        self::assertSame('Gadget', $gadget->getProperty('title'));

        // The same values as the database storage indexes for fr.
        $config = $directory->getTranslateConfig();
        $base = $this->base($directory, 'widget');
        self::assertSame($config->resolveValues($this->stored('products', 'widget'), 'fr'), ['title' => $widget->getProperty('title'), 'body' => $widget->getProperty('body'), 'header.subtitle' => $widget->getNestedProperty('header.subtitle')]);
        self::assertSame('A widget', $base->withLanguage('fr')->getProperty('body'));
        self::assertSame($base, $base->withLanguage('en'));
    }

    public function testEmptyValuesAreNotTranslations(): void
    {
        $this->rows('products', ['blank' => ['title' => 'Blank', 'body' => 'Body', '_translations' => ['fr' => ['title' => '', 'body' => null]]]]);
        $blank = $this->base($this->directory(), 'blank');

        self::assertFalse($blank->hasTranslation('fr'));
        self::assertSame(['fr' => 'missing', 'de' => 'missing'], $blank->getTranslationStatus());
        self::assertSame('Blank', $blank->getTranslation('fr')->getProperty('title'));
        self::assertSame(['en'], $blank->getLanguages());
    }

    public function testStatusAndLanguages(): void
    {
        $directory = $this->directory();
        $widget = $this->base($directory, 'widget');
        $gadget = $this->base($directory, 'gadget');

        self::assertSame(['fr' => 'partial', 'de' => 'complete'], $widget->getTranslationStatus());
        self::assertSame(['fr' => 'missing', 'de' => 'missing'], $gadget->getTranslationStatus());
        self::assertSame(['en', 'fr', 'de'], $widget->getLanguages());
        self::assertSame(['en'], $gadget->getLanguages());
        self::assertSame(['fr' => 'partial', 'de' => 'complete'], $widget->getTranslation('fr')->getTranslationStatus(), 'a translated instance reports its base');

        // An object with no source values in its translatable fields and no translations is missing, not complete.
        $this->rows('products', ['empty' => ['title' => '', 'price' => 1], 'only' => ['title' => '', '_translations' => ['fr' => ['title' => 'Seul']]]]);
        $directory = $this->directory();
        self::assertSame(['fr' => 'missing', 'de' => 'missing'], $this->base($directory, 'empty')->getTranslationStatus());
        self::assertSame(['fr' => 'complete', 'de' => 'missing'], $this->base($directory, 'only')->getTranslationStatus());

        // The status over some fields only (the ones a caller may read): de is complete in title and body.
        self::assertSame(['fr' => 'complete', 'de' => 'complete'], $widget->getTranslationStatus(['title']));
        self::assertSame(['fr' => 'missing', 'de' => 'complete'], $widget->getTranslationStatus(['body', 'nope']));
    }

    public function testSavingATranslationWritesOnlyChangedTranslatableFields(): void
    {
        $directory = $this->directory();
        $fr = $this->base($directory, 'gadget')->getTranslation('fr');

        $fr->update(['title' => 'Gadget FR', 'price' => 99, 'body' => 'A gadget']);
        self::assertSame(5, $fr->getProperty('price'), 'a translated instance ignores shared fields');
        $fr->save();

        $row = $this->stored('products', 'gadget');
        self::assertSame('Gadget', $row['title'], 'the base data is untouched');
        self::assertSame(5, $row['price']);
        self::assertSame(['fr' => ['title' => 'Gadget FR']], $row['_translations'], 'only the changed field is stored, the unchanged fallback value is not');
        self::assertSame('fr', $fr->getLanguage());
        self::assertSame(['fr' => 'partial', 'de' => 'missing'], $fr->getTranslationStatus());

        // Saving again after more changes keeps what was stored.
        $fr->update(['body' => 'Un gadget']);
        $fr->save();
        self::assertSame(['fr' => ['title' => 'Gadget FR', 'body' => 'Un gadget']], $this->stored('products', 'gadget')['_translations']);
    }

    public function testATranslationNeverWritesOverAChangedBase(): void
    {
        $directory = $this->directory();
        $fr = $this->base($directory, 'widget')->getTranslation('fr');

        // Someone changes the price in the source language while the translation is open.
        $other = $this->base($this->directory(), 'widget');
        $other->update(['price' => 21]);
        $other->save();

        $fr->update(['title' => 'Le widget bleu']);
        $fr->save();

        $row = $this->stored('products', 'widget');
        self::assertSame(21, $row['price'], 'the stored base is read again: the new price stays');
        self::assertSame('Le widget bleu', $row['_translations']['fr']['title']);
        self::assertSame('Klein', $row['_translations']['de']['header']['subtitle'], 'other languages stay');
    }

    public function testSavingTheBaseAfterItsTranslationKeepsTheTranslation(): void
    {
        $directory = $this->directory();
        $base = $this->base($directory, 'widget');
        $fr = $base->getTranslation('fr');

        $fr->update(['title' => 'Le widget bleu']);
        $fr->save();

        // The base the translation came from holds the saved overlay.
        self::assertSame($base, $fr->getTranslationBase(), 'the translation keeps its base');
        self::assertSame('Le widget bleu', $base->getTranslationOverlay('fr')['title']);
        self::assertSame('Le widget bleu', $base->getTranslation('fr')->getProperty('title'));
        self::assertSame($this->stored('products', 'widget')['_translations'], $base->getTranslationOverlay());

        // Any instance of the key loaded later in the request holds it too.
        $again = $this->base($directory, 'widget');
        self::assertSame('Le widget bleu', $again->getTranslationOverlay('fr')['title'], 'no stale base in the directory caches');

        // Saving the base afterwards keeps the translation.
        $base->update(['price' => 25]);
        $base->save();

        $row = $this->stored('products', 'widget');
        self::assertSame(25, $row['price']);
        self::assertSame('Le widget bleu', $row['_translations']['fr']['title'], 'the French translation survives the base save');
        self::assertSame('Blaues Widget', $row['_translations']['de']['title']);
    }

    public function testATranslationSavedAfterItsBaseKeepsTheBaseChanges(): void
    {
        $directory = $this->directory();
        $base = $this->base($directory, 'widget');
        $fr = $base->getTranslation('fr');

        // The base is saved while its French instance is open, then the translation is saved.
        $base->update(['price' => 30, 'title' => 'Big Blue Widget']);
        $base->save();
        $fr->update(['body' => 'Un widget']);
        $fr->save();

        $row = $this->stored('products', 'widget');
        self::assertSame(30, $row['price'], 'the translation reads the stored base again');
        self::assertSame('Big Blue Widget', $row['title']);
        self::assertSame(['title' => 'Widget bleu', 'body' => 'Un widget'], $row['_translations']['fr']);
        self::assertSame(30, $base->getProperty('price'));
        self::assertSame('Un widget', $base->getTranslationOverlay('fr')['body']);

        // And the base can be saved once more without losing either.
        $base->update(['price' => 31]);
        $base->save();
        $row = $this->stored('products', 'widget');
        self::assertSame(31, $row['price']);
        self::assertSame('Un widget', $row['_translations']['fr']['body']);
    }

    public function testNoStaleBaseStaysInTheDirectoryCaches(): void
    {
        $directory = $this->directory();
        $base = $this->base($directory, 'widget');

        // A translated instance that doesn't hold this base (one that came from a cache) is saved in the same second.
        $flex = $this->grav['flex'];
        $types = new ReflectionProperty($flex, 'types');
        $before = $types->getValue($flex);
        $flex->addDirectory($directory);
        try {
            $fr = unserialize(serialize($base->getTranslation('fr')));
        } finally {
            $types->setValue($flex, $before);
        }
        $fr->update(['title' => 'Widget bleu ciel']);
        $fr->save();

        $again = $this->base($directory, 'widget');
        self::assertNotSame($base, $again, 'the object cache dropped the base it held');
        self::assertSame('Widget bleu ciel', $again->getTranslationOverlay('fr')['title']);
        self::assertSame('Widget bleu ciel', $directory->withContentLanguage('fr', static fn(FlexDirectory $d) => $d->getObject('widget'))->getProperty('title'));
    }

    public function testAStaleBaseNeverDropsATranslationSavedElsewhere(): void
    {
        $stale = $this->base($this->directory(), 'widget');

        // Another instance (another directory, as in another request) saves a translation and removes one.
        $other = $this->base($this->directory(), 'widget');
        $fr = $other->getTranslation('fr');
        $fr->update(['title' => 'Widget bleu nuit']);
        $fr->save();
        $other->removeTranslation('de');

        // The stale base edits a shared field: the overlay it holds in memory is out of date, and is not written.
        $stale->update(['price' => 40]);
        $stale->save();

        $row = $this->stored('products', 'widget');
        self::assertSame(40, $row['price']);
        self::assertSame(['fr' => ['title' => 'Widget bleu nuit']], $row['_translations'], 'the stored overlay is kept: the French value stays, German stays removed');
        self::assertSame(['fr' => ['title' => 'Widget bleu nuit']], $stale->getTranslationOverlay(), 'the saved base holds what was written');

        // The same through a batch save.
        $fr = $other->getTranslation('fr');
        $fr->update(['body' => 'Un widget']);
        $fr->save();
        $stale->update(['price' => 41]);
        $stale->getFlexDirectory()->saveObjects([$stale]);
        $row = $this->stored('products', 'widget');
        self::assertSame(41, $row['price']);
        self::assertSame(['title' => 'Widget bleu nuit', 'body' => 'Un widget'], $row['_translations']['fr']);
    }

    public function testAnOverlayChangedOnTheBaseIsWrittenForTheLanguagesItChanged(): void
    {
        // Code that edits the overlay of a base object itself (the prune command) writes the languages it changed,
        // and keeps every other language as stored.
        $base = $this->base($this->directory(), 'widget');

        $other = $this->base($this->directory(), 'widget')->getTranslation('fr');
        $other->update(['body' => 'Un widget']);
        $other->save();

        $overlay = $base->getTranslationOverlay();
        unset($overlay['de']['header']);
        $base->setNestedProperty('_translations', $overlay);
        $base->save();

        $row = $this->stored('products', 'widget');
        self::assertSame(['title' => 'Blaues Widget', 'body' => 'Ein Widget'], $row['_translations']['de'], 'the changed language is written');
        self::assertSame(['title' => 'Widget bleu', 'body' => 'Un widget'], $row['_translations']['fr'], 'the language it did not change stays as stored');

        // Removing every value of a language on the base removes the language.
        $overlay = $base->getTranslationOverlay();
        unset($overlay['de']);
        $base->setNestedProperty('_translations', $overlay);
        $base->save();
        self::assertSame(['fr'], array_keys($this->stored('products', 'widget')['_translations']));
    }

    public function testACopyKeepsItsOverlay(): void
    {
        $base = $this->base($this->directory(), 'widget');
        $data = ['title' => 'Blue Widget copy', 'price' => 19, '_translations' => $base->getProperty('_translations')];
        $copy = $base->getFlexDirectory()->createObject($data, 'widget-copy');
        $copy->create('widget-copy');

        self::assertSame($this->stored('products', 'widget')['_translations'], $this->stored('products', 'widget-copy')['_translations']);
    }

    public function testEmptyValuesRemoveATranslation(): void
    {
        $fr = $this->base($this->directory(), 'widget')->getTranslation('fr');
        $fr->update(['title' => '']);
        $fr->save();

        $row = $this->stored('products', 'widget');
        self::assertArrayNotHasKey('fr', $row['_translations'], 'a language left with no values is removed');
        self::assertArrayHasKey('de', $row['_translations']);
        self::assertSame('Blue Widget', $row['title']);

        // The saved instance shows what the language resolves to now: the cleared field falls back to the source,
        // and a shared field changed in the storage meanwhile is current too.
        self::assertSame('Blue Widget', $fr->getProperty('title'));
        $other = $this->base($this->directory(), 'widget');
        $other->update(['price' => 25]);
        $other->save();
        $fr->update(['body' => 'Un widget']);
        $fr->save();
        self::assertSame('Un widget', $fr->getProperty('body'));
        self::assertSame(25, $fr->getProperty('price'));
        self::assertSame('Blue Widget', $fr->getProperty('title'));

        // Saving again writes nothing it didn't change.
        $fr->save();
        self::assertSame(['body' => 'Un widget'], $this->stored('products', 'widget')['_translations']['fr']);
    }

    public function testATranslationIsCheckedOnlyOnTheValuesItWrites(): void
    {
        $this->rows('books', ['hobbit' => ['title' => 'The Hobbit', 'summary' => 'A story', '_translations' => ['fr' => ['title' => 'Le Hobbit', 'summary' => 'Une histoire']]]]);
        $fields = "    title: { type: text, translate: true, validate: { required: true, max: 20 } }\n    summary: { type: text, translate: true }\n    isbn: { type: text, validate: { required: true } }\n";
        $directory = $this->directory('books', $fields);

        // Clearing a required translatable field removes the French value: the field falls back to the source. The
        // empty required shared field (data from before it was required) is not the translation's to fix.
        $fr = $this->base($directory, 'hobbit')->getTranslation('fr');
        $fr->update(['title' => '']);
        $fr->save();
        self::assertSame(['fr' => ['summary' => 'Une histoire']], $this->stored('books', 'hobbit')['_translations']);

        // A value it writes is still checked.
        $fr = $this->base($this->directory('books', $fields), 'hobbit')->getTranslation('fr');
        try {
            $fr->update(['title' => str_repeat('x', 30)]);
            self::fail('a too long title is refused');
        } catch (\Grav\Common\Data\ValidationException $e) {
            self::assertArrayHasKey('title', $e->getMessages());
            self::assertArrayNotHasKey('isbn', $e->getMessages());
        }

        // The base object is checked as before.
        $base = $this->base($this->directory('books', $fields), 'hobbit');
        $this->expectException(\Grav\Common\Data\ValidationException::class);
        $base->update(['summary' => 'Changed']);
    }

    public function testATranslatedListIsCheckedOnItsItems(): void
    {
        $this->rows('offices', ['hq' => ['title' => 'HQ', 'contacts' => [['name' => 'Ann', 'email' => 'ann@example.com']]]]);
        $fields = "    title: { type: text, translate: true }\n"
            // `array: true` as flex-objects and the form plugins set it for a list: its items validate as `contacts.*.name`.
            . "    contacts:\n      type: list\n      array: true\n      translate: true\n      fields:\n"
            . "        .name: { type: text, validate: { max: 10 } }\n"
            . "        .email: { type: email }\n";

        $fr = $this->base($this->directory('offices', $fields), 'hq')->getTranslation('fr');
        try {
            $fr->update(['contacts' => [['name' => str_repeat('x', 20), 'email' => 'not-an-email']]]);
            self::fail('invalid list items are refused');
        } catch (\Grav\Common\Data\ValidationException $e) {
            self::assertNotEmpty($e->getMessages());
            foreach (array_keys($e->getMessages()) as $name) {
                self::assertStringStartsWith('contacts.', (string)$name);
            }
        }
        self::assertArrayNotHasKey('_translations', $this->stored('offices', 'hq'));

        // Clearing the whole list removes the language's value, and valid items are stored.
        $fr = $this->base($this->directory('offices', $fields), 'hq')->getTranslation('fr');
        $fr->update(['contacts' => [['name' => 'Anne', 'email' => 'anne@example.com']]]);
        $fr->save();
        self::assertSame([['name' => 'Anne', 'email' => 'anne@example.com']], $this->stored('offices', 'hq')['_translations']['fr']['contacts']);
        $fr->update(['contacts' => []]);
        $fr->save();
        self::assertArrayNotHasKey('_translations', $this->stored('offices', 'hq'));
    }

    public function testClearingARequiredTranslatableFieldNeverStoresAFilteredValue(): void
    {
        // A required field's filter turns an empty value into one of its type (a datetime into now, a number into 0,
        // a list into ['']). Clearing it in a translation removes the language's value instead.
        $config = $this->grav['config'];
        $format = $config->get('system.pages.dateformat.default');
        $config->set('system.pages.dateformat.default', 'Y-m-d H:i');
        try {
            $this->rows('events', ['launch' => [
                'title' => 'Launch',
                'starts' => '2026-05-01 09:00',
                'seats' => 10,
                'tags' => ['a'],
                'header' => ['note' => 'Note'],
                '_translations' => ['fr' => ['title' => 'Lancement', 'starts' => '2026-05-02 10:00', 'seats' => 12, 'tags' => ['b'], 'header' => ['note' => 'Remarque']]],
            ]]);
            $fields = "    title: { type: text, translate: true }\n"
                . "    starts: { type: datetime, translate: true, validate: { required: true } }\n"
                . "    seats: { type: number, translate: true, validate: { required: true } }\n"
                . "    tags: { type: text, translate: true, validate: { type: list, required: true } }\n"
                . "    header.note: { type: number, translate: true, validate: { required: true } }\n";
            $directory = $this->directory('events', $fields);

            $fr = $this->base($directory, 'launch')->getTranslation('fr');
            $fr->update(['starts' => '', 'seats' => '', 'tags' => '', 'header' => ['note' => '']]);
            $fr->save();

            self::assertSame(['fr' => ['title' => 'Lancement']], $this->stored('events', 'launch')['_translations']);
            self::assertSame('2026-05-01 09:00', $fr->getProperty('starts'), 'the cleared field falls back');
            self::assertSame(10, $fr->getProperty('seats'));

            // A field the update doesn't name is left as it is.
            $fr->update(['title' => 'Lancement 2']);
            $fr->save();
            self::assertSame(['fr' => ['title' => 'Lancement 2']], $this->stored('events', 'launch')['_translations']);
        } finally {
            $config->set('system.pages.dateformat.default', $format);
        }
    }

    public function testExplicitValuesAreStoredEvenWhenEqualToTheFallback(): void
    {
        $fr = $this->base($this->directory(), 'widget')->getTranslation('fr');
        $fr->setTranslatedValues(['body' => 'A widget', 'price' => 1]);
        $fr->save();

        $row = $this->stored('products', 'widget');
        self::assertSame(['title' => 'Widget bleu', 'body' => 'A widget'], $row['_translations']['fr']);
        self::assertSame(19, $row['price']);
    }

    public function testTheSourceLanguageNeverGetsAnOverlay(): void
    {
        $directory = $this->directory();
        $base = $this->base($directory, 'widget');
        self::assertSame($base, $base->getTranslation('en'));

        $config = $directory->getTranslateConfig();
        $this->expectException(InvalidArgumentException::class);
        $config->withValues(['title' => 'x'], 'en', ['title' => 'y']);
    }

    public function testAStoredSourceOverlayIsIgnored(): void
    {
        $this->rows('products', ['odd' => ['title' => 'Odd', '_translations' => ['en' => ['title' => 'Ignored']]]]);
        $odd = $this->base($this->directory(), 'odd');

        self::assertSame(['en'], $odd->getLanguages());
        self::assertSame('Odd', $odd->getTranslation('fr')->getProperty('title'));
    }

    public function testATranslatedInstanceIsStoredAsItsBase(): void
    {
        $directory = $this->directory();
        $fr = $this->base($directory, 'widget')->getTranslation('fr');
        $fr->update(['title' => 'Widget très bleu']);

        $row = $fr->prepareStorage();
        self::assertSame('Blue Widget', $row['title']);
        self::assertSame(19, $row['price']);
        self::assertSame('Widget très bleu', $row['_translations']['fr']['title']);
        self::assertSame('Blaues Widget', $row['_translations']['de']['title']);

        // The batch save goes through the translated instance's own save().
        $directory->saveObjects([$fr]);
        $stored = $this->stored('products', 'widget');
        self::assertSame('Blue Widget', $stored['title']);
        self::assertSame('Widget très bleu', $stored['_translations']['fr']['title']);
    }

    public function testRefreshResolvesTheTranslationAgain(): void
    {
        $directory = $this->directory();
        $fr = $this->base($directory, 'widget')->getTranslation('fr');

        // Another request translates the body.
        $other = $this->base($this->directory(), 'widget')->getTranslation('fr');
        $other->update(['body' => 'Un widget']);
        $other->save();
        touch($this->root . '/data/products/widget/item.json', time() + 5);
        clearstatcache();
        // As in the next request, where the storage reads the metadata from the file again.
        $directory->getStorage()->getMetaData(['widget'], true);

        self::assertTrue($fr->refresh());
        self::assertTrue($fr->isTranslation());
        self::assertSame('Un widget', $fr->getProperty('body'));
        self::assertSame(19, $fr->getProperty('price'));
        self::assertArrayNotHasKey('_translations', $fr->jsonSerialize(), 'a refresh does not bring the base data in');

        // Saving after the refresh keeps both translated values and writes nothing else.
        $fr->update(['title' => 'Widget bleu clair']);
        $fr->save();
        self::assertSame(['title' => 'Widget bleu clair', 'body' => 'Un widget'], $this->stored('products', 'widget')['_translations']['fr']);
    }

    public function testARefreshedBaseNeverWritesTheOverlayItWasRefreshedTo(): void
    {
        foreach ([false, true] as $keepMissing) {
            $this->rows('products', ['refresh' . (int)$keepMissing => [
                'title' => 'Blue Widget',
                'price' => 19,
                '_translations' => ['fr' => ['title' => 'v1'], 'de' => ['title' => 'Blaues Widget']],
            ]]);
            $key = 'refresh' . (int)$keepMissing;
            $file = $this->root . "/data/products/{$key}/item.json";
            $directory = $this->directory();
            $base = $this->base($directory, $key);

            // Another request changes the French title: the base refreshes and holds it.
            $fr = $this->base($this->directory(), $key)->getTranslation('fr');
            $fr->update(['title' => 'v2']);
            $fr->save();
            touch($file, time() + 5);
            clearstatcache();
            $directory->getStorage()->getMetaData([$key], true);
            self::assertTrue($base->refresh($keepMissing));
            self::assertSame('v2', $base->getTranslationOverlay('fr')['title']);

            // Another request changes it again and removes German, then the refreshed base saves a shared field.
            $other = $this->base($this->directory(), $key);
            $fr = $other->getTranslation('fr');
            $fr->update(['title' => 'v3']);
            $fr->save();
            $other->removeTranslation('de');
            $base->update(['price' => 30]);
            $base->save();

            $row = $this->stored('products', $key);
            self::assertSame(30, $row['price']);
            self::assertSame(['fr' => ['title' => 'v3']], $row['_translations'], 'keepMissing ' . var_export($keepMissing, true) . ': the stored overlay is kept, German is not brought back');
        }
    }

    public function testARefreshWithKeepMissingNeverBringsBackARemovedTranslation(): void
    {
        $directory = $this->directory();
        $base = $this->base($directory, 'widget');

        // Another request removes every translation, so the stored row has no overlay at all.
        $other = $this->base($this->directory(), 'widget');
        $other->removeTranslation('de');
        $other->removeTranslation('fr');
        touch($this->root . '/data/products/widget/item.json', time() + 5);
        clearstatcache();
        $directory->getStorage()->getMetaData(['widget'], true);

        self::assertTrue($base->refresh(true));
        self::assertSame([], $base->getTranslationOverlay(), 'the overlay is the stored one');
        $base->save();
        self::assertArrayNotHasKey('_translations', $this->stored('products', 'widget'));
    }

    public function testRemoveAndDelete(): void
    {
        $directory = $this->directory();
        $base = $this->base($directory, 'widget');

        self::assertTrue($base->removeTranslation('de'));
        self::assertFalse($base->removeTranslation('de'));
        self::assertSame(['fr'], array_keys($this->stored('products', 'widget')['_translations']));
        self::assertSame(['fr' => 'partial', 'de' => 'missing'], $base->getTranslationStatus());

        $fr = $base->getTranslation('fr');
        try {
            $fr->delete();
            self::fail('a translated instance can not be deleted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('removeTranslation', $e->getMessage());
        }
        self::assertTrue($base->exists());

        $this->expectException(InvalidArgumentException::class);
        $base->removeTranslation('en');
    }

    public function testUpdateNeverReplacesTheOverlay(): void
    {
        $base = $this->base($this->directory(), 'widget');
        $base->update(['title' => 'Red Widget', '_translations' => ['fr' => ['title' => 'Hacked']]]);
        $base->save();

        $row = $this->stored('products', 'widget');
        self::assertSame('Red Widget', $row['title']);
        self::assertSame('Widget bleu', $row['_translations']['fr']['title']);
    }

    public function testUpdateNeverWritesTheOverlayThroughDottedKeys(): void
    {
        $base = $this->base($this->directory(), 'widget');
        $base->update(['title' => 'Red Widget', '_translations.fr' => null, '_translations.de.title' => 'Hacked', '_translations.xx.price' => 1]);
        $base->save();

        $row = $this->stored('products', 'widget');
        self::assertSame('Red Widget', $row['title']);
        self::assertSame(['fr', 'de'], array_keys($row['_translations']));
        self::assertSame('Widget bleu', $row['_translations']['fr']['title']);
        self::assertSame('Blaues Widget', $row['_translations']['de']['title']);

        // A translated instance takes translatable fields only, never a path into the overlay.
        $fr = $this->base($this->directory(), 'widget')->getTranslation('fr');
        $fr->update(['_translations.de' => null, '_translations' => ['de' => null]]);
        $fr->save();
        self::assertSame('Blaues Widget', $this->stored('products', 'widget')['_translations']['de']['title']);
    }

    public function testCacheKeyPerLanguage(): void
    {
        $base = $this->base($this->directory(), 'widget');

        self::assertSame('o.products.widget', $base->getCacheKey());
        self::assertSame('o.products.widget.fr', $base->getTranslation('fr')->getCacheKey());
        self::assertSame('o.products.widget.de', $base->getTranslation('de')->getCacheKey());

        $flex = $this->grav['flex'];
        $types = new ReflectionProperty($flex, 'types');
        $before = $types->getValue($flex);
        $flex->addDirectory($base->getFlexDirectory());
        try {
            $copy = unserialize(serialize($base->getTranslation('fr')));
        } finally {
            $types->setValue($flex, $before);
        }
        self::assertTrue($copy->isTranslation());
        self::assertSame('o.products.widget.fr', $copy->getCacheKey());
        self::assertSame('Widget bleu', $copy->getProperty('title'));
        self::assertSame('Blue Widget', $copy->getTranslationBase()->getProperty('title'), 'an unserialized translation loads its base');
    }

    public function testObjectsLoadInTheActiveLanguageOnTheFrontend(): void
    {
        $directory = $this->directory();
        $this->grav['language']->setActive('fr');

        self::assertSame('fr', $directory->getContentLanguage());
        $widget = $directory->getObject('widget');
        self::assertTrue($widget->isTranslation());
        self::assertSame('Widget bleu', $widget->getProperty('title'));
        self::assertSame($widget, $directory->getObject('widget'), 'the same instance for the rest of the request');
        self::assertSame('Gadget', $directory->getCollection()->get('gadget')->getProperty('title'));

        // An explicit language wins over the active one.
        $directory->setContentLanguage('de');
        self::assertSame('Blaues Widget', $directory->getObject('widget')->getProperty('title'));
        $directory->setContentLanguage(null);

        // Admin and API requests (both register $grav['admin']) load base objects, whatever the active language.
        $this->grav['admin'] = new stdClass();
        self::assertSame('en', $directory->getContentLanguage());
        self::assertFalse($directory->getObject('widget')->isTranslation());
        self::assertSame('Blue Widget', $directory->getObject('widget')->getProperty('title'));
        self::assertSame('Widget bleu', $directory->withContentLanguage('fr', static fn(FlexDirectory $d) => $d->getObject('widget'))->getProperty('title'));
    }

    public function testAFrontendFormInAnotherLanguageSavesThatLanguage(): void
    {
        $directory = $this->directory();
        $this->grav['language']->setActive('fr');

        // The form edits the object as the page shows it: its translatable fields go to French, shared fields are
        // edited in the source language (as in the API and Admin2), so a price sent with it is left alone.
        $form = \Grav\Framework\Flex\FlexForm::instance(['directory' => $directory, 'key' => 'gadget']);
        self::assertTrue($form->getObject()->isTranslation());
        $form->submit(['title' => 'Gadget FR', 'body' => 'A gadget', 'price' => 99]);
        self::assertSame([], $form->getErrors(), (string)$form->getError());

        $row = $this->stored('products', 'gadget');
        self::assertSame('Gadget', $row['title']);
        self::assertSame(5, $row['price']);
        self::assertSame(['fr' => ['title' => 'Gadget FR']], $row['_translations']);
    }

    public function testAFrontendFormInAnotherLanguageIsCheckedOnTheValuesItWrites(): void
    {
        $config = $this->grav['config'];
        $format = $config->get('system.pages.dateformat.default');
        $config->set('system.pages.dateformat.default', 'Y-m-d H:i');
        try {
            $this->rows('books', ['hobbit' => [
                'title' => 'The Hobbit',
                'starts' => '2026-05-01 09:00',
                '_translations' => ['fr' => ['title' => 'Le Hobbit', 'starts' => '2026-05-02 10:00']],
            ]]);
            $fields = "    title: { type: text, translate: true, validate: { required: true, max: 20 } }\n"
                . "    starts: { type: datetime, translate: true, validate: { required: true } }\n"
                . "    isbn: { type: text, validate: { required: true } }\n";
            $directory = $this->directory('books', $fields);
            $this->grav['language']->setActive('fr');

            // Clearing required translatable fields removes the French values (they fall back), and the empty
            // required shared field (data from before it was required) is not the translation's to fix.
            $form = \Grav\Framework\Flex\FlexForm::instance(['directory' => $directory, 'key' => 'hobbit']);
            self::assertTrue($form->getObject()->isTranslation());
            $form->submit(['title' => '', 'starts' => '', 'isbn' => '']);
            self::assertSame([], $form->getErrors(), (string)$form->getError());
            self::assertArrayNotHasKey('_translations', $this->stored('books', 'hobbit'));

            // A value it writes is still checked.
            $form = \Grav\Framework\Flex\FlexForm::instance(['directory' => $this->directory('books', $fields), 'key' => 'hobbit']);
            $form->submit(['title' => str_repeat('x', 30), 'starts' => '', 'isbn' => '']);
            self::assertArrayHasKey('title', $form->getErrors());
            self::assertArrayNotHasKey('isbn', $form->getErrors());
            self::assertArrayNotHasKey('_translations', $this->stored('books', 'hobbit'));
        } finally {
            $config->set('system.pages.dateformat.default', $format);
        }
    }

    public function testATranslationLeavesMediaToTheSourceLanguage(): void
    {
        // Media is shared by every language, like any shared field: a translated instance takes no file changes,
        // so it never holds a file list (or files to write) that its save() would not store.
        $this->rows('products', ['photo' => ['title' => 'Photo', 'image' => ['a.txt' => ['name' => 'a.txt', 'type' => 'text/plain']]]]);
        file_put_contents($this->root . '/data/products/photo/a.txt', 'a');
        $directory = $this->directory('products', self::FIELDS . "    image: { type: file, destination: 'self@' }\n");

        $fr = $this->base($directory, 'photo')->getTranslation('fr');
        $before = $fr->getProperty('image');
        $fr->update(['title' => 'Photo FR'], ['image' => ['a.txt' => null]]);
        self::assertSame($before, $fr->getProperty('image'));
        $fr->save();

        self::assertFileExists($this->root . '/data/products/photo/a.txt');
        $row = $this->stored('products', 'photo');
        self::assertSame(['fr' => ['title' => 'Photo FR']], $row['_translations']);
        self::assertSame(['a.txt' => ['name' => 'a.txt', 'type' => 'text/plain']], $row['image']);
    }

    public function testCollectionsFilterSearchAndSortOnResolvedValues(): void
    {
        $directory = $this->directory();

        $sorted = static fn(FlexDirectory $d): array => $d->getIndex()->sort(['title' => 'ASC'])->getKeys();
        self::assertSame(['widget', 'gadget'], $directory->withContentLanguage('en', $sorted));
        self::assertSame(['gadget', 'widget'], $directory->withContentLanguage('fr', $sorted), 'sorted on the French titles, cached apart from English');
        self::assertSame(['widget', 'gadget'], $directory->withContentLanguage('en', $sorted));

        $search = static fn(FlexDirectory $d): array => $d->getIndex()->search('bleu')->getKeys();
        self::assertSame(['widget'], $directory->withContentLanguage('fr', $search));
        self::assertSame([], $directory->withContentLanguage('en', $search));

        $filter = static fn(FlexDirectory $d): array => $d->getIndex()->filterBy(['title' => 'Blaues Widget'])->getKeys();
        self::assertSame(['widget'], $directory->withContentLanguage('de', $filter));
        self::assertSame([], $directory->withContentLanguage('fr', $filter));
    }

    public function testADirectoryWithoutTranslatableFieldsIsUnchanged(): void
    {
        $directory = $this->directory('products', "    title: { type: text }\n    price: { type: number }\n");
        $this->grav['language']->setActive('fr');

        self::assertFalse($directory->isTranslatable());
        self::assertSame('', $directory->getContentLanguage());
        self::assertNull($directory->getConfig('data.translate'));

        $widget = $directory->getObject('widget');
        self::assertFalse($widget->isTranslation());
        self::assertSame('Blue Widget', $widget->getProperty('title'));
        self::assertSame('o.products.widget', $widget->getCacheKey());
        self::assertSame('', $widget->getLanguage());
        self::assertSame([], $widget->getLanguages());
        self::assertSame([], $widget->getTranslationStatus());
        self::assertFalse($widget->hasTranslation('fr'));
        self::assertSame($widget, $widget->getTranslation('fr'));
        self::assertNull($widget->getTranslation('fr', false));
        self::assertIsArray($widget->getProperty('_translations'), 'stored data is read as it is');
    }

    public function testASingleLanguageSiteIsUnchanged(): void
    {
        $this->languages(['en']);
        $directory = $this->directory();

        self::assertFalse($directory->isTranslatable());
        self::assertSame(['title', 'body', 'header.subtitle'], $directory->getTranslateConfig()->getFields(), 'the fields are still listed for the doctor');
        $widget = $directory->getObject('widget');
        self::assertFalse($widget->isTranslation());
        self::assertSame('Blue Widget', $widget->getProperty('title'));
        self::assertSame('', $widget->getLanguage());
        self::assertSame($widget, $widget->getTranslation('fr'));
    }

    public function testPagesKeepTheirOwnTranslations(): void
    {
        foreach (['hasTranslation', 'getTranslation', 'getLanguages', 'getLanguage'] as $method) {
            $declaring = (new ReflectionMethod(PageObject::class, $method))->getDeclaringClass()->getName();
            self::assertNotSame(FlexObject::class, $declaring, "pages keep their own {$method}()");
        }

        $pages = new FlexDirectory('pages', 'blueprints://flex/pages.yaml', ['enabled' => true]);
        self::assertFalse($pages->isTranslatable());
        self::assertSame('', $pages->getContentLanguage());
    }

    public function testTheStorageGetsTheTranslationSettingsAndLanguageAsOptions(): void
    {
        $directory = $this->directory();
        $file = $this->root . '/products.yaml';
        file_put_contents($file, str_replace('Grav\\Framework\\Flex\\Storage\\FolderStorage', 'FlexTranslateTestStorage', (string)file_get_contents($file)));
        $directory = new FlexDirectory('products', $file, ['enabled' => true]);

        $storage = $directory->getStorage();
        self::assertInstanceOf(FlexTranslateTestStorage::class, $storage);
        $options = $storage->options;
        self::assertIsCallable($options['translate_config'] ?? null);
        self::assertIsCallable($options['content_language'] ?? null);
        self::assertSame($directory->getTranslateConfig(), $options['translate_config'](), 'the directory\'s own settings');
        self::assertSame('en', $options['content_language']());
        $directory->setContentLanguage('fr');
        self::assertSame('fr', $options['content_language'](), 'read when asked, so a later language change is seen');
        self::assertArrayNotHasKey('translate_config', (array)$directory->getConfig('data.storage.options'), 'the configuration is not changed');

        // A directory that is gone leaves the storage untranslated instead of keeping the directory in memory.
        unset($directory, $storage);
        gc_collect_cycles();
        self::assertFalse($options['translate_config']()->isEnabled());
        self::assertSame('', $options['content_language']());
    }

    public function testPureHelpers(): void
    {
        $config = FlexTranslateConfig::create(['title', 'meta.alt'], 'en', ['en', 'fr'], true, ['fr' => ['fr', 'en']]);
        $data = ['title' => 'T', 'meta' => ['alt' => 'A']];

        $data = $config->withValues($data, 'fr', ['title' => 'TF', 'meta.alt' => 'AF', 'price' => 3]);
        self::assertSame(['fr' => ['title' => 'TF', 'meta' => ['alt' => 'AF']]], $data['_translations'], 'only translatable fields are written');
        self::assertSame(['fr' => 'complete'], $config->getStatus($data));

        $data = $config->withValues($data, 'fr', ['meta.alt' => '']);
        self::assertSame(['fr' => ['title' => 'TF']], $data['_translations'], 'emptied parents are removed');
        self::assertSame(['fr' => 'partial'], $config->getStatus($data));

        $data = $config->withoutLanguage($data, 'fr');
        self::assertArrayNotHasKey('_translations', $data);
        self::assertSame(['fr' => 'missing'], $config->getStatus($data));
        self::assertSame(['fr', 'en'], $config->getChain('fr', false));
        self::assertSame(['de', 'en'], $config->getChain('de'), 'an unsupported language falls back to the source');
    }
}

/**
 * A folder storage that keeps the options its directory created it with.
 */
class FlexTranslateTestStorage extends \Grav\Framework\Flex\Storage\FolderStorage
{
    /** @var array */
    public $options;

    public function __construct(array $options)
    {
        $this->options = $options;
        parent::__construct($options);
    }
}
