<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Common\Page\Media;
use Grav\Common\Page\Medium\ImageMedium;
use Grav\Common\Page\Medium\MediumFactory;

/**
 * Each srcset width is the width of the file it points at, whatever was
 * queued on the image and in whatever order. getgrav/grav#4438.
 */
class ImageMediumSrcsetWidthTest extends \Codeception\Test\Unit
{
    /** @var Grav */
    protected $grav;

    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $this->dir = sys_get_temp_dir() . '/grav-srcset-width-' . uniqid('', true);
        Folder::create($this->dir);
    }

    protected function tearDown(): void
    {
        Folder::delete($this->dir);
        parent::tearDown();
    }

    private function jpeg(string $name, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $file = $this->dir . '/' . $name;
        imagejpeg($image, $file);

        return $file;
    }

    private function photo(): ImageMedium
    {
        $medium = MediumFactory::fromFile($this->jpeg('photo.jpg', 1600, 800));
        $this->assertInstanceOf(ImageMedium::class, $medium);

        return $medium;
    }

    /**
     * @return array<int, array{0:int,1:int}> descriptor => [width descriptor, width of the file], in srcset order
     */
    private function measured(string $srcset): array
    {
        $entries = [];
        foreach (explode(', ', $srcset) as $entry) {
            [$url, $descriptor] = explode(' ', $entry);
            $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
            // The untouched original is served from where it is, outside GRAV_ROOT here.
            $file = is_file($path) ? $path : GRAV_ROOT . '/' . ltrim($path, '/');
            [$w] = getimagesize($file);
            $entries[] = [(int) $descriptor, $w];
        }

        return $entries;
    }

    private function assertDescriptorsMatch(array $expectedWidths, string $srcset): void
    {
        $measured = $this->measured($srcset);
        foreach ($measured as [$descriptor, $actual]) {
            $this->assertSame($actual, $descriptor, "srcset advertises {$descriptor}w for a {$actual}px file: {$srcset}");
        }
        $this->assertSame($expectedWidths, array_column($measured, 1));
    }

    public function testDerivativesAlone(): void
    {
        $this->assertDescriptorsMatch([320, 640, 960, 1600], $this->photo()->derivatives([320, 640, 960])->srcset(false));
    }

    public function testResizeBeforeDerivatives(): void
    {
        $this->assertDescriptorsMatch([320, 640, 800], $this->photo()->resize(800)->derivatives([320, 640])->srcset(false));
    }

    public function testResizeAfterDerivatives(): void
    {
        // The resize reaches each derivative at its share of the image's width.
        $this->assertDescriptorsMatch([320, 640, 800], $this->photo()->derivatives([640, 1280])->resize(800)->srcset(false));
    }

    public function testResizeWithRetinaFile(): void
    {
        $this->jpeg('photo.jpg', 800, 400);
        $this->jpeg('photo@2x.jpg', 1600, 800);

        $medium = (new Media($this->dir))['photo.jpg'];
        $this->assertInstanceOf(ImageMedium::class, $medium);

        $this->assertDescriptorsMatch([400, 800], $medium->resize(400)->srcset(false));
    }

    public function testOneCandidatePerWidth(): void
    {
        // The derivative and the resized image come out the same width.
        $srcset = $this->photo()->resize(800)->derivatives([400, 800])->srcset(false);

        $this->assertDescriptorsMatch([400, 800], $srcset);
    }
}
