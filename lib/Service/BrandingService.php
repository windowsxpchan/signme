<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IURLGenerator;

/** Company name, accent colour and logo shown to signers (signing pages, emails, certificate). */
class BrandingService
{
    public const MAX_LOGO = 512 * 1024;

    public function __construct(private IAppConfig $config, private IAppData $appData, private IURLGenerator $urls)
    {
    }

    public function company(): string
    {
        return $this->config->getValueString('signme', 'brand_name', '');
    }

    public function color(): string
    {
        $c = $this->config->getValueString('signme', 'brand_color', '');
        return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : '';
    }

    /** @throws \DomainException */
    public function save(string $company, string $color): void
    {
        $company = trim(preg_replace('/\s+/u', ' ', $company) ?? '');
        if (mb_strlen($company) > 100) {
            throw new \DomainException(L::t('The company name can be up to 100 characters.'));
        }
        $color = strtolower(trim($color));
        if ($color !== '' && !preg_match('/^#[0-9a-f]{6}$/', $color)) {
            throw new \DomainException(L::t('Choose a colour like #0f766e.'));
        }
        $this->config->setValueString('signme', 'brand_name', $company);
        $this->config->setValueString('signme', 'brand_color', $color);
    }

    public function logoVersion(): string
    {
        return $this->config->getValueString('signme', 'brand_logo', '');
    }

    public function logoUrl(): ?string
    {
        $v = $this->logoVersion();
        return $v !== '' ? $this->urls->linkToRoute('signme.branding.logo', ['v' => $v]) : null;
    }

    /** @return array{0:string,1:string}|null bytes and MIME type */
    public function logo(): ?array
    {
        if ($this->logoVersion() === '') {
            return null;
        }
        try {
            $bytes = $this->appData->getFolder('branding')->getFile('logo')->getContent();
        } catch (NotFoundException) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        return $info ? [$bytes, $info['mime']] : null;
    }

    /**
     * PNG or JPEG only: SVG could carry scripts.
     * @throws \DomainException
     */
    public function setLogo(string $bytes): void
    {
        $info = strlen($bytes) <= self::MAX_LOGO ? @getimagesizefromstring($bytes) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) || $info[0] > 4000 || $info[1] > 4000) {
            throw new \DomainException(L::t('Upload a PNG or JPEG logo of up to 512 KB.'));
        }
        try {
            $folder = $this->appData->getFolder('branding');
        } catch (NotFoundException) {
            $folder = $this->appData->newFolder('branding');
        }
        $folder->fileExists('logo') ? $folder->getFile('logo')->putContent($bytes) : $folder->newFile('logo', $bytes);
        $this->config->setValueString('signme', 'brand_logo', substr(hash('sha256', $bytes), 0, 12));
    }

    public function removeLogo(): void
    {
        try {
            $this->appData->getFolder('branding')->delete();
        } catch (NotFoundException) {
        }
        $this->config->setValueString('signme', 'brand_logo', '');
    }

    /** For page templates. */
    public function forPage(): array
    {
        $c = $this->color();
        return ['company' => $this->company(), 'color' => $c, 'textColor' => $c !== '' ? self::textOn($c) : '', 'logoUrl' => $this->logoUrl()];
    }

    /** Black or white, whichever reads better on the colour. */
    public static function textOn(string $hex): string
    {
        [$r, $g, $b] = array_map(fn($x) => hexdec($x) / 255, str_split(substr($hex, 1), 2));
        $lin = fn($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $l = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
        return $l > 0.179 ? '#000000' : '#ffffff';
    }
}
