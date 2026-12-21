<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use Psr\Log\LoggerInterface;

/**
 * Envelope PDFs live in the app's private storage (appdata), so a user editing or
 * deleting the file in Files can never alter what was signed. Copies of the signed
 * PDF are written into people's Files for convenience.
 */
class FileService
{
    public const MAX_BYTES = 25 * 1024 * 1024;
    public const SIGNED_FOLDER = 'Signed documents';

    public function __construct(
        private IAppData $appData,
        private IRootFolder $rootFolder,
        private LoggerInterface $logger,
    ) {
    }

    private function folder(string $uid, bool $create): ISimpleFolder
    {
        try {
            return $this->appData->getFolder('envelopes')->getFolder($uid);
        } catch (NotFoundException $e) {
            if (!$create) {
                throw $e;
            }
        }
        try {
            $root = $this->appData->getFolder('envelopes');
        } catch (NotFoundException) {
            $root = $this->appData->newFolder('envelopes');
        }
        return $root->newFolder($uid);
    }

    public function put(string $uid, string $which, string $bytes): void
    {
        $f = $this->folder($uid, true);
        if ($f->fileExists("$which.pdf")) {
            $f->getFile("$which.pdf")->putContent($bytes);
        } else {
            $f->newFile("$which.pdf", $bytes);
        }
    }

    public function get(string $uid, string $which): ?string
    {
        try {
            return $this->folder($uid, false)->getFile("$which.pdf")->getContent();
        } catch (NotFoundException) {
            return null;
        }
    }

    /** Any other file of an envelope, such as a signer's attachment, stored under its exact name. */
    public function putBlob(string $uid, string $name, string $bytes): void
    {
        $f = $this->folder($uid, true);
        if ($f->fileExists($name)) {
            $f->getFile($name)->putContent($bytes);
        } else {
            $f->newFile($name, $bytes);
        }
    }

    public function getBlob(string $uid, string $name): ?string
    {
        try {
            return $this->folder($uid, false)->getFile($name)->getContent();
        } catch (NotFoundException) {
            return null;
        }
    }

    public function deleteBlob(string $uid, string $name): void
    {
        try {
            $this->folder($uid, false)->getFile($name)->delete();
        } catch (NotFoundException) {
        }
    }

    public function delete(string $uid): void
    {
        try {
            $this->folder($uid, false)->delete();
        } catch (NotFoundException) {
        }
    }

    /** A PDF the user can read in their Files, or null. */
    public function userPdf(string $userId, int $fileId): ?File
    {
        $node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
        if (!$node instanceof File || !$node->isReadable() || $node->getMimetype() !== 'application/pdf') {
            return null;
        }
        return $node;
    }

    /** Recent PDFs in the user's Files, newest first, for the picker. */
    public function recentPdfs(string $userId, int $limit = 60): array
    {
        $out = [];
        foreach ($this->rootFolder->getUserFolder($userId)->searchByMime('application/pdf') as $n) {
            if ($n instanceof File) {
                $out[] = $n;
            }
        }
        usort($out, fn(File $a, File $b) => $b->getMTime() <=> $a->getMTime());
        $userFolder = $this->rootFolder->getUserFolder($userId);
        return array_map(fn(File $f) => [
            'id' => $f->getId(),
            'name' => $f->getName(),
            'path' => $userFolder->getRelativePath($f->getPath()),
            'size' => $f->getSize(),
            'mtime' => $f->getMTime(),
        ], array_slice($out, 0, $limit));
    }

    /**
     * Saves a copy into the user's Files. Prefers the folder of $nearFileId when the user
     * can write there, otherwise "Signed documents". Returns the new file id.
     */
    public function saveToUser(string $userId, string $fileName, string $bytes, ?int $nearFileId = null): ?int
    {
        try {
            $userFolder = $this->rootFolder->getUserFolder($userId);
            $target = null;
            if ($nearFileId) {
                $src = $userFolder->getFirstNodeById($nearFileId);
                $parent = $src?->getParent();
                if ($parent instanceof Folder && ($parent->getPermissions() & Constants::PERMISSION_CREATE)) {
                    $target = $parent;
                }
            }
            if (!$target) {
                $target = $userFolder->nodeExists(self::SIGNED_FOLDER)
                    ? $userFolder->get(self::SIGNED_FOLDER)
                    : $userFolder->newFolder(self::SIGNED_FOLDER);
                if (!$target instanceof Folder) {
                    return null;
                }
            }
            $file = $target->newFile($target->getNonExistingName($fileName), $bytes);
            return $file->getId();
        } catch (\Throwable $e) {
            $this->logger->warning('SignMe could not save a signed copy to Files', ['exception' => $e, 'app' => 'signme']);
            return null;
        }
    }

    public static function signedName(string $title): string
    {
        $base = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/', ' ', $title) ?? '');
        $base = preg_replace('/\.pdf$/i', '', $base) ?: 'Document';
        return mb_substr($base, 0, 180) . ' (signed).pdf';
    }
}
