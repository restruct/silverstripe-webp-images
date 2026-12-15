<?php

namespace Restruct\Silverstripe\WebpImages\Tests;

use SilverStripe\Assets\File;
use SilverStripe\Assets\Storage\DBFile;
use SilverStripe\Dev\SapphireTest;

/**
 * $Image.SignedPicture without restruct/silverstripe-signed-asset-urls: it renders exactly as
 * $Image.Picture (unsigned), as the README says. CI installs that module, so its extensions are
 * removed for this class (illegal_extensions skips a class that does not exist, so the test runs
 * the same way where the module is not installed at all).
 */
class SignedPictureWithoutSigningTest extends SapphireTest
{
    use WebpTestHelpers;

    protected $usesDatabase = true;

    protected static $illegal_extensions = [
        DBFile::class => ['Restruct\\SilverStripe\\SignedAssetUrls\\Extensions\\SignedUrlDBFileExtension'],
        File::class => ['Restruct\\SilverStripe\\SignedAssetUrls\\Extensions\\SignedUrlFileExtension'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->activateTestAssetStore();
    }

    protected function tearDown(): void
    {
        $this->resetTestAssetStore();
        parent::tearDown();
    }

    public function testRendersAsPictureForAProtectedImage(): void
    {
        $variant = $this->makeImage('nosign-draft.jpg', 'jpg', false)->ScaleWidth(200);
        $this->assertFalse($variant->hasMethod('AutoURL'), 'signing is not available in this test');

        $html = (string) $variant->SignedPicture('m');
        $this->assertStringNotContainsString('/signed-asset/', $html);
        $this->assertStringContainsString('<source type="image/webp"', $html);
        $this->assertSame((string) $variant->Picture(), $html);
    }

    public function testRendersAsPictureOnTheRecord(): void
    {
        $image = $this->makeImage('nosign-orig.jpg', 'jpg', false);

        $this->assertSame((string) $image->Picture(), (string) $image->SignedPicture());
    }
}
