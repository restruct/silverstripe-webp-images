<?php

namespace Restruct\Silverstripe\WebpImages\Tests;

use Restruct\Silverstripe\WebpImages\WebpImages;
use SilverStripe\Assets\Storage\DBFile;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;

/**
 * $Image.SignedPicture($policy): $Image.Picture with every <source> srcset and the <img> fallback
 * signed through restruct/silverstripe-signed-asset-urls (its AutoURL), so a protected image
 * renders for anonymous visitors. A public image renders exactly as Picture does.
 *
 * CI installs signed-asset-urls, so these tests take the signing branch there. Without it, each
 * test checks the documented fallback instead (SignedPicture renders as Picture): the suite has
 * no skips, CI runs with failOnSkipped. SignedPictureWithoutSigningTest covers that fallback with
 * the module installed but its extensions removed.
 */
class SignedPictureTest extends SapphireTest
{
    use WebpTestHelpers;

    protected $usesDatabase = true;

    /**
     * signed-asset-urls' DBFile extension, by name: the class may not exist
     */
    private const SIGNED_URL_EXTENSION = 'Restruct\\SilverStripe\\SignedAssetUrls\\Extensions\\SignedUrlDBFileExtension';

    /**
     * Its config holder, by name, for the policies map
     */
    private const SIGNING_SERVICE = 'Restruct\\SilverStripe\\SignedAssetUrls\\Services\\AssetUrlSigningService';

    protected function setUp(): void
    {
        parent::setUp();
        $this->activateTestAssetStore();
        Environment::setEnv('ASSET_SIGNING_SECRET', 'test-signing-secret-0123456789');
    }

    protected function tearDown(): void
    {
        $this->resetTestAssetStore();
        parent::tearDown();
    }

    private function signingInstalled(): bool
    {
        return class_exists(self::SIGNED_URL_EXTENSION);
    }

    /**
     * Every srcset of the <source>s, in order
     *
     * @return string[]
     */
    private function srcsets(string $html): array
    {
        preg_match_all('#<source type="[^"]+" srcset="([^"]+)">#', $html, $m);
        return array_map('html_entity_decode', $m[1]);
    }

    private function imgSrc(string $html): string
    {
        $this->assertSame(1, preg_match('#<img [^>]*src="([^"]+)"#', $html, $m), 'one <img> with a src');
        return html_entity_decode($m[1]);
    }

    public function testProtectedImageGetsSignedSourcesAndFallback(): void
    {
        $variant = $this->makeImage('sp-draft.jpg', 'jpg', false)->ScaleWidth(200);
        $html = trim((string) $variant->SignedPicture());

        if (!$this->signingInstalled()) {
            $this->assertSame(trim((string) $variant->Picture()), $html);
            return;
        }

        $this->assertStringStartsWith('<picture>', $html);
        $this->assertStringEndsWith('</picture>', $html);
        $srcsets = $this->srcsets($html);
        $this->assertCount(1, $srcsets);
        $this->assertStringStartsWith('/signed-asset/', $srcsets[0]);
        $this->assertMatchesRegularExpression('#__[^/?]*_ExtRewrite[^/?]*\.webp\?s=[^&]+&e=\d+#', $srcsets[0]);

        # the fallback is the jpeg, signed, not swapped for the WebP variant by the signing hook
        $src = $this->imgSrc($html);
        $this->assertStringStartsWith('/signed-asset/', $src);
        $this->assertMatchesRegularExpression('#\.jpg\?s=[^&]+&e=\d+#', $src);
        $this->assertStringNotContainsString('ExtRewrite', $src);
    }

    public function testPublishedButRestrictedImageIsSigned(): void
    {
        # the case an anonymous visitor can be served: signed-asset-urls refuses unpublished files
        # by default (check_published_status), a published restricted one it serves on a signature
        $image = $this->makeImage('sp-restricted.jpg', 'jpg', false);
        $image->CanViewType = 'LoggedInUsers';
        $image->write();
        $image->publishSingle();
        $variant = $image->ScaleWidth(200);
        $html = (string) $variant->SignedPicture();

        if (!$this->signingInstalled()) {
            $this->assertSame((string) $variant->Picture(), $html);
            return;
        }
        $this->assertStringStartsWith('/signed-asset/', $this->srcsets($html)[0]);
        $this->assertStringStartsWith('/signed-asset/', $this->imgSrc($html));
    }

    public function testFallbackImgKeepsTheCoreAttributes(): void
    {
        $image = $this->makeImage('sp-attrs.jpg', 'jpg', false);
        $image->Title = 'A "quoted" title';
        $image->write();
        $html = (string) $image->ScaleWidth(200)->SignedPicture();

        $this->assertStringContainsString('width="200"', $html);
        $this->assertStringContainsString('height="150"', $html);
        $this->assertStringContainsString('alt="A &quot;quoted&quot; title"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
    }

    public function testAvifSourceIsSignedToo(): void
    {
        WebpImages::config()->merge('picture_formats', ['avif' => true]);
        $variant = $this->makeImage('sp-avif.jpg', 'jpg', false)->ScaleWidth(200);
        $html = (string) $variant->SignedPicture();

        if (!$this->signingInstalled()) {
            $this->assertSame((string) $variant->Picture(), $html);
            return;
        }
        $canAvif = WebpImages::singleton()->convert($variant, 'avif') !== null;
        $srcsets = $this->srcsets($html);
        $this->assertCount($canAvif ? 2 : 1, $srcsets);
        foreach ($srcsets as $srcset) {
            $this->assertStringStartsWith('/signed-asset/', $srcset);
        }
        if ($canAvif) {
            $this->assertMatchesRegularExpression('#\.avif\?s=#', $srcsets[0]);
        }
    }

    public function testPublicImageRendersExactlyAsPicture(): void
    {
        # AutoURL hands out the plain URL for a public file; SignedPicture then is Picture, which
        # stays safe for shared caches
        $variant = $this->makeImage('sp-public.jpg')->ScaleWidth(200);
        $html = (string) $variant->SignedPicture();

        $this->assertStringNotContainsString('/signed-asset/', $html);
        $this->assertSame((string) $variant->Picture(), $html);
    }

    public function testPolicyIsPassedThrough(): void
    {
        $variant = $this->makeImage('sp-policy.jpg', 'jpg', false)->ScaleWidth(200);
        if (!$this->signingInstalled()) {
            $this->assertSame((string) $variant->Picture(), (string) $variant->SignedPicture('m'));
            return;
        }

        $service = self::SIGNING_SERVICE;
        $service::config()->set('policies', ['tiny' => ['ttl' => 77, 'session' => false]]);

        $before = time();
        $html = (string) $variant->SignedPicture('tiny');
        $after = time();

        $urls = array_merge($this->srcsets($html), [$this->imgSrc($html)]);
        $this->assertCount(2, $urls);
        foreach ($urls as $url) {
            $this->assertSame(1, preg_match('#[?&]e=(\d+)#', $url, $m), $url);
            $this->assertGreaterThanOrEqual($before + 77, (int) $m[1]);
            $this->assertLessThanOrEqual($after + 77, (int) $m[1]);
            $this->assertStringNotContainsString('ss=1', $url);
        }

        # a raw TTL works as it does for AutoURL
        $html = (string) $variant->SignedPicture(600);
        $this->assertSame(1, preg_match('#[?&]e=(\d+)#', $this->imgSrc($html), $m));
        $this->assertGreaterThanOrEqual($before + 600, (int) $m[1]);
    }

    public function testFromATemplateWithAPolicy(): void
    {
        $image = $this->makeImage('sp-tpl.jpg', 'jpg', false);
        $html = $this->renderString("\$ScaleWidth(200).SignedPicture('m')", $image);

        $this->assertStringContainsString('<source type="image/webp"', $html);
        if ($this->signingInstalled()) {
            $this->assertStringContainsString('srcset="/signed-asset/', $html);
            $this->assertMatchesRegularExpression('#<img [^>]*src="/signed-asset/[^"]+\.jpg\?#', $html);
        }
    }

    public function testOnTheOriginal(): void
    {
        $image = $this->makeImage('sp-orig.jpg', 'jpg', false);
        $html = (string) $image->SignedPicture();

        $this->assertStringContainsString('<source type="image/webp"', $html);
        if ($this->signingInstalled()) {
            $this->assertMatchesRegularExpression('#<img [^>]*src="/signed-asset/[^"]*sp-orig\.jpg\?#', $html);
        }
    }

    public function testLeavesTheImageAsItWas(): void
    {
        $variant = $this->makeImage('sp-after.jpg', 'jpg', false)->ScaleWidth(200);
        $variant->SignedPicture();

        # the fallback is signed with WebP off temporarily; the variant itself still converts
        $this->assertStringEndsWith('.webp', $variant->getURL());
        $this->assertNull(WebpImages::singleton()->getFlag($variant));
    }

    public function testGifRendersASignedPlainImg(): void
    {
        $html = trim((string) $this->makeImage('sp.gif', 'gif', false)->ScaleWidth(200)->SignedPicture());

        $this->assertStringStartsWith('<img', $html);
        $this->assertStringNotContainsString('<picture', $html);
        if ($this->signingInstalled()) {
            $this->assertStringStartsWith('/signed-asset/', $this->imgSrc($html));
        }
    }

    public function testMissingFileRendersNothingLikePicture(): void
    {
        $empty = DBFile::create();
        $this->assertSame(trim((string) $empty->Picture()), trim((string) $empty->SignedPicture()));
    }
}
