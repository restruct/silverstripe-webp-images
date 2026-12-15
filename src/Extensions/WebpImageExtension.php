<?php

declare(strict_types=1);

namespace Restruct\Silverstripe\WebpImages\Extensions;

use Restruct\Silverstripe\WebpImages\WebpImages;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Storage\DBFile;
use SilverStripe\Core\Extension;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;

/**
 * Template helpers, on the Image record and on its variants (DBFile):
 *
 * - `$Image.ScaleWidth(400).DisableWebP` / `$Image.DisableWebP.ScaleWidth(400)`: keep this image
 *   in its own format.
 * - `$Image.EnableWebP`: convert this image even where the config would not (an original, a CMS
 *   request, `enabled: false`).
 * - `$Image.ScaleWidth(400).Picture`: a <picture> with AVIF/WebP <source>s and the jpeg/png <img>
 *   as fallback (template Restruct/Silverstripe/WebpImages/Picture, overridable in a theme).
 * - `$Image.ScaleWidth(400).SignedPicture('m')`: the same, with every URL signed by
 *   restruct/silverstripe-signed-asset-urls for a protected image (per visitor: never cache it
 *   in a shared cache). Picture itself stays unsigned.
 *
 * 2.x kept Enable/Disable as one global "next URL" flag, which `$Image.DisableWebP` alone could not
 * use (the template engine calls getURL() more than once). The flag is now held per image object,
 * and variants made from a flagged object afterwards inherit it.
 *
 * @extends Extension<File|DBFile>
 */
class WebpImageExtension extends Extension
{
    /**
     * Convert this image (and variants made from it afterwards) regardless of config
     *
     * @return File|DBFile
     */
    public function EnableWebP()
    {
        $this->flag(true);
        return $this->getOwner();
    }

    /**
     * Keep this image (and variants made from it afterwards) in its own format
     *
     * @return File|DBFile
     */
    public function DisableWebP()
    {
        $this->flag(false);
        return $this->getOwner();
    }

    /**
     * Render this image as <picture>: one <source> per configured format (WebpImages.picture_formats,
     * eg avif then webp), then the image in its own format as the <img> fallback. A format that
     * cannot be produced (no AVIF support in GD/Imagick, a gif, `enabled: false`) is left out; with
     * no sources left the template renders the plain <img>.
     */
    public function Picture(): DBHTMLText
    {
        $owner = $this->getOwner();
        $service = WebpImages::singleton();
        $file = $this->getDBFile();

        $sources = [];
        $flag = $file ? $service->getFlag($owner) : false;
        $convert = $file && $flag !== false && ($flag === true || $service->isEnabled()) && $service->isConvertible($file);
        if ($convert) {
            $sourceURL = (string) $file->getSourceURL(false);
            foreach ($service->getPictureFormats() as $format) {
                $url = $service->getConvertedURL($file, $sourceURL, $format);
                if ($url !== null) {
                    $sources[] = ['Format' => $format, 'Type' => 'image/' . $format, 'SrcSet' => $url];
                }
            }
        }

        $listClass = class_exists('SilverStripe\\Model\\List\\ArrayList')
            ? 'SilverStripe\\Model\\List\\ArrayList'  # Silverstripe 6
            : 'SilverStripe\\ORM\\ArrayList';          # Silverstripe 5

        return $owner->renderWith('Restruct\\Silverstripe\\WebpImages\\Picture', [
            'Sources' => new $listClass($sources),
            'Img' => DBField::create_field('HTMLFragment', $this->renderFallback()),
        ]);
    }

    /**
     * Picture, with every <source> srcset and the <img> fallback signed by
     * restruct/silverstripe-signed-asset-urls (its AutoURL), so a protected image (draft, or
     * restricted with CanViewType) shows for visitors who could not load it otherwise.
     *
     * - $policy is handed to AutoURL as is: a policy name ('ss', 'm', ...) or a TTL in seconds;
     *   null = that module's defaults.
     * - A public image renders exactly as Picture (AutoURL gives the plain URL for those).
     * - Without signed-asset-urls (no AutoURL on the file) it renders as Picture, unsigned.
     *
     * The output of a protected image is per visitor and expires (and with a session-bound policy
     * belongs to one session): never put it in a partial cache or any other shared cache.
     *
     * @param string|int|null $policy policy name or TTL, as AutoURL takes it
     */
    public function SignedPicture(string|int|null $policy = null): DBHTMLText
    {
        $owner = $this->getOwner();
        $file = $this->getDBFile();
        # soft dependency: AutoURL and requiresSignedURL come from signed-asset-urls' DBFile
        # extension; checked on the object, so a project that removed the extension is covered too
        if (!$file || !$file->hasMethod('AutoURL') || !$file->requiresSignedURL()) {
            return $this->Picture();
        }

        $service = WebpImages::singleton();
        $sources = [];
        $flag = $service->getFlag($owner);
        $convert = $flag !== false && ($flag === true || $service->isEnabled()) && $service->isConvertible($file);
        if ($convert) {
            foreach ($service->getPictureFormats() as $format) {
                $converted = $service->getConvertedFile($file, $format);
                # a variant of the same stored file, so it is signed under the original's
                # permissions; a converted file is not converted again by the signing hook
                $url = $converted ? $converted->AutoURL($policy) : null;
                if ($url) {
                    $sources[] = ['Format' => $format, 'Type' => 'image/' . $format, 'SrcSet' => $url];
                }
            }
        }

        $listClass = class_exists('SilverStripe\\Model\\List\\ArrayList')
            ? 'SilverStripe\\Model\\List\\ArrayList'  # Silverstripe 6
            : 'SilverStripe\\ORM\\ArrayList';          # Silverstripe 5

        return $owner->renderWith('Restruct\\Silverstripe\\WebpImages\\Picture', [
            'Sources' => new $listClass($sources),
            'Img' => DBField::create_field('HTMLFragment', $this->renderSignedFallback($file, $policy)),
        ]);
    }

    /**
     * The <img> in the image's own format: rendered right here with WebP switched off for the
     * owner, then the previous flag restored, so the owner (eg a $Image used again further down
     * the template) is left exactly as it was.
     */
    protected function renderFallback(): string
    {
        # trimmed: the core image template ends in a newline, which would land inside <picture>
        return $this->withWebpOff(fn () => trim((string) $this->getOwner()->forTemplate()));
    }

    /**
     * The <img> of SignedPicture: our own markup, because core's image template always uses the
     * unsigned getURL(). The attributes are core's (getAttributes(): width, height, alt, loading,
     * plus anything set with setAttribute() or an updateAttributes extension), with src replaced
     * by the signed URL of the image in its own format. WebP is off for the owner meanwhile, so
     * signed-asset-urls' signing hook does not swap the fallback for the WebP variant.
     */
    protected function renderSignedFallback(DBFile $file, string|int|null $policy): string
    {
        return $this->withWebpOff(function () use ($file, $policy): string {
            $attributes = (array) $this->getOwner()->getAttributes();
            $signed = $file->AutoURL($policy);
            if ($signed) {
                $attributes['src'] = $signed;
            }
            # core's attribute builder (AttributesHTML trait) and the shape of its image template
            # (<img $AttributesHTML />): same filtering and escaping as an unsigned <img>
            return '<img ' . $this->getOwner()->getAttributesHTML($attributes) . ' />';
        });
    }

    /**
     * Run $callback with WebP switched off for the owner (and its DBFile), then put the previous
     * flags back, whatever the callback does
     */
    protected function withWebpOff(callable $callback): mixed
    {
        $service = WebpImages::singleton();
        $targets = $this->flagTargets();
        $previous = [];
        foreach ($targets as $i => $target) {
            $previous[$i] = $service->getFlag($target);
            $service->setFlag($target, false);
        }
        try {
            return $callback();
        } finally {
            foreach ($targets as $i => $target) {
                $service->setFlag($target, $previous[$i]);
            }
        }
    }

    protected function flag(bool $enabled): void
    {
        $service = WebpImages::singleton();
        foreach ($this->flagTargets() as $target) {
            $service->setFlag($target, $enabled);
        }
    }

    /**
     * The objects a flag must be set on. A variant is one DBFile; the Image record is the record
     * (which its variants find through their failover chain) plus its own DBFile field, because
     * the record's getURL() goes through that field, which has no link back to the record.
     *
     * @return object[]
     */
    protected function flagTargets(): array
    {
        $owner = $this->getOwner();
        $targets = [$owner];
        if ($owner instanceof File && $owner->File instanceof DBFile) {
            $targets[] = $owner->File;
        }
        return $targets;
    }

    /**
     * The stored file behind the owner: the owner itself for a variant, the File field for a record
     */
    protected function getDBFile(): ?DBFile
    {
        $owner = $this->getOwner();
        if ($owner instanceof DBFile) {
            return $owner->exists() ? $owner : null;
        }
        if ($owner instanceof File && $owner->File instanceof DBFile && $owner->File->exists()) {
            return $owner->File;
        }
        return null;
    }
}
