<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexLabels;

/**
 * Derived language keys for Flex labels (`FLEX_<TYPE>.…`) and their lookup with the blueprint text as fallback.
 */
class FlexLabelsTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;

    /** @var string|null */
    protected $root;

    /** @var string[] Language entries set by a test, removed again in tearDown(). */
    protected $added = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Languages of the test site are en (default), fr and vi.
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
    }

    protected function tearDown(): void
    {
        foreach ($this->added as $path) {
            $this->grav['languages']->undef($path);
        }
        if ($this->root) {
            TestFolder::delete($this->root);
        }

        parent::tearDown();
    }

    public function testTypeKey(): void
    {
        self::assertSame('FLEX_BOOKS', FlexLabels::typeKey('books'));
        self::assertSame('FLEX_USER_ACCOUNTS', FlexLabels::typeKey('user-accounts'));
        self::assertSame('FLEX_MY_TYPE_2', FlexLabels::typeKey('my.type_2'));
    }

    public function testTwoTypesCanMapToTheSameKey(): void
    {
        // The doctor reports this; the convention itself does not prevent it.
        self::assertSame(FlexLabels::typeKey('a-b'), FlexLabels::typeKey('a_b'));
    }

    public function testFieldPartKeepsNestedFieldsApart(): void
    {
        self::assertSame('TITLE', FlexLabels::fieldPart('title'));
        self::assertSame('HEADER__AUTHOR', FlexLabels::fieldPart('header.author'));
        self::assertNotSame(FlexLabels::fieldPart('meta.label'), FlexLabels::fieldPart('meta_label'));
        // A key segment holds only A-Z, 0-9 and `_`, as the Translations section takes keys.
        self::assertSame('FIRST_NAME', FlexLabels::fieldPart('first-name'));
        self::assertSame('SEO_META__OG_TITLE', FlexLabels::fieldPart('seo-meta.og title'));
        self::assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]*(?:\\.[A-Z0-9_]+)+$/', FlexLabels::fieldKey('contacts', 'first-name', 'label'));
    }

    public function testOptionPart(): void
    {
        self::assertSame('DRAFT', FlexLabels::optionPart('draft'));
        self::assertSame('IN_REVIEW', FlexLabels::optionPart('in-review'));
        self::assertSame('A_B', FlexLabels::optionPart('a -- b'));
        self::assertSame('DRAFT', FlexLabels::optionPart('-draft-'));
        self::assertSame('3', FlexLabels::optionPart(3));
        self::assertSame('0', FlexLabels::optionPart(0));
        self::assertNull(FlexLabels::optionPart('-'));
        self::assertNull(FlexLabels::optionPart(''));
        self::assertNull(FlexLabels::optionPart('!?'));

        // Collisions within one field are possible; the doctor reports them and those options keep their text.
        self::assertSame(FlexLabels::optionPart('in review'), FlexLabels::optionPart('in-review'));
    }

    public function testKeys(): void
    {
        self::assertSame('FLEX_BOOKS.TITLE', FlexLabels::titleKey('books'));
        self::assertSame('FLEX_BOOKS.DESCRIPTION', FlexLabels::descriptionKey('books'));
        self::assertSame('FLEX_BOOKS.FIELDS.HEADER__AUTHOR.LABEL', FlexLabels::fieldKey('books', 'header.author', 'label'));
        self::assertSame('FLEX_BOOKS.FIELDS.PRICE.COLUMN', FlexLabels::fieldKey('books', 'price', 'COLUMN'));
        self::assertSame('FLEX_BOOKS.FIELDS.STATUS.OPTIONS.IN_REVIEW', FlexLabels::optionKey('books', 'status', 'in-review'));
        self::assertNull(FlexLabels::optionKey('books', 'status', '-'));
    }

    public function testIsKey(): void
    {
        self::assertTrue(FlexLabels::isKey('PLUGIN_ADMIN.TITLE'));
        self::assertTrue(FlexLabels::isKey('FLEX_BOOKS.FIELDS.TITLE.LABEL'));
        self::assertFalse(FlexLabels::isKey('Title'));
        self::assertFalse(FlexLabels::isKey('TITLE'));
        self::assertFalse(FlexLabels::isKey('e.g. a value'));
    }

    public function testResolveHit(): void
    {
        $this->setString('fr', 'FLEX_BOOKS.TITLE', 'Livres');

        self::assertSame('Livres', FlexLabels::resolve('FLEX_BOOKS.TITLE', 'Books', ['fr', 'en']));
    }

    public function testResolveMissReturnsThePlainFallback(): void
    {
        self::assertSame('Books', FlexLabels::resolve('FLEX_BOOKS.TITLE', 'Books', ['fr', 'en']));
    }

    public function testResolveMissTranslatesAKeyFallback(): void
    {
        $this->setString('fr', 'PLUGIN_TEST_LABELS.BOOKS', 'Bouquins');

        self::assertSame('Bouquins', FlexLabels::resolve('FLEX_BOOKS.TITLE', 'PLUGIN_TEST_LABELS.BOOKS', ['fr']));
        // A key fallback that nothing translates comes back as it is.
        self::assertSame('PLUGIN_TEST_LABELS.NOTHING', FlexLabels::resolve('FLEX_BOOKS.TITLE', 'PLUGIN_TEST_LABELS.NOTHING', ['fr']));
    }

    public function testResolveFollowsTheLanguageChain(): void
    {
        $this->setString('en', 'FLEX_BOOKS.TITLE', 'Library');

        self::assertSame('Library', FlexLabels::resolve('FLEX_BOOKS.TITLE', 'Books', ['fr', 'en']));
        self::assertSame('Books', FlexLabels::resolve('FLEX_BOOKS.TITLE', 'Books', ['fr']));
    }

    public function testResolveTreatsANamespaceAsAMiss(): void
    {
        $this->setString('fr', 'FLEX_BOOKS.FIELDS.TITLE.LABEL', 'Titre');

        self::assertSame('Fields', FlexLabels::resolve('FLEX_BOOKS.FIELDS', 'Fields', ['fr']));
    }

    public function testDirectoryTitleAndDescription(): void
    {
        $books = $this->directory('books', "title: Books\ndescription: A small library\n");

        self::assertSame('Books', $books->getTitle());
        self::assertSame('A small library', $books->getDescription());

        $this->setString('fr', 'FLEX_BOOKS.TITLE', 'Livres');
        $this->setString('fr', 'FLEX_BOOKS.DESCRIPTION', 'Une petite bibliothèque');

        self::assertSame('Livres', $books->getTranslatedTitle(['fr', 'en']));
        self::assertSame('Une petite bibliothèque', $books->getTranslatedDescription(['fr', 'en']));
        self::assertSame('Books', $books->getTranslatedTitle(['en']));
    }

    public function testDirectoryTitleFollowsTheActiveLanguage(): void
    {
        $books = $this->directory('books', "title: Books\n");
        $this->setString('fr', 'FLEX_BOOKS.TITLE', 'Livres');

        $language = $this->grav['language'];
        $active = $language->getActive();
        try {
            $language->setActive('fr');
            self::assertSame('Livres', $books->getTitle());
        } finally {
            $language->setActive($active);
        }
    }

    public function testDirectoryWithoutTitleUsesTheType(): void
    {
        $books = $this->directory('books', "type: flex-objects\n");
        self::assertSame('Books', $books->getTitle());
        self::assertSame('', $books->getDescription());

        $this->setString('fr', 'FLEX_BOOKS.TITLE', 'Livres');
        self::assertSame('Livres', $books->getTranslatedTitle(['fr']));
    }

    public function testKeyTitleIsReturnedAsWritten(): void
    {
        // Callers translate a key title the way they always have; a derived key never replaces it.
        $books = $this->directory('books', "title: PLUGIN_TEST_LABELS.BOOKS\n");
        $this->setString('fr', 'FLEX_BOOKS.TITLE', 'Livres');

        self::assertSame('PLUGIN_TEST_LABELS.BOOKS', $books->getTranslatedTitle(['fr']));
        self::assertSame('PLUGIN_TEST_LABELS.BOOKS', $books->getTitle());
    }

    private function directory(string $type, string $yaml): FlexDirectory
    {
        $this->root = 'tests/_output/flex-labels-' . bin2hex(random_bytes(4));
        mkdir(GRAV_ROOT . "/{$this->root}", 0777, true);
        $file = GRAV_ROOT . "/{$this->root}/{$type}.yaml";
        file_put_contents($file, $yaml . "form:\n  fields:\n    title: { type: text }\n");

        return new FlexDirectory($type, $file, ['enabled' => true]);
    }

    private function setString(string $lang, string $key, string $value): void
    {
        $this->grav['languages']->set("{$lang}.{$key}", $value);
        $this->added[] = $lang . '.' . explode('.', $key)[0];
    }
}
