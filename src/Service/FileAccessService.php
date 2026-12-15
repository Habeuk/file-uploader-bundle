<?php
declare(strict_types = 1);
namespace Habeuk\FileUploaderBundle\Service;

use Habeuk\FileUploaderBundle\Entity\Files;
use Habeuk\FileUploaderBundle\Repository\FilesRepository;
use Habeuk\HbkSymfony\Shared\Doctrine\BaseUser;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Vich\UploaderBundle\Storage\StorageInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

class FileAccessService {
  
  private const DEFAULT_THUMBNAIL_FILTER = 'cadre_max_100x100_';
  
  private const PUBLIC_CACHE_MAX_AGE = 86400 * 30;
  
  // 30 jours
  public function __construct(private readonly FilesRepository $filesRepository, private readonly UploaderHelper $uploaderHelper,
    private readonly StorageInterface $storage, private readonly CacheManager $imagineCacheManager,
    private readonly AuthorizationCheckerInterface $authorizationChecker, private readonly Security $security, private readonly LoggerInterface $logger) {}
  
  /**
   * Récupère les données formatées d'un fichier pour l'affichage.
   *
   * @return array<string, mixed>
   */
  public function getFileData(Files|int $data, string $filter = self::DEFAULT_THUMBNAIL_FILTER): array {
    $file = $this->findFileOrFail($data);
    return $this->formatFileData($file, $filter);
  }
  
  /**
   * Sert un fichier (public ou privé) en vérifiant les droits.
   *
   * Point d'entrée unique recommandé.
   */
  public function serve(Files|int $data, bool $forceDownload = false): BinaryFileResponse {
    $file = $this->findFileOrFail($data);
    
    if ($file->isPrivateFile()) {
      $this->checkAccess($file);
    }
    
    return $this->createBinaryResponse($file, $forceDownload);
  }
  
  /**
   * Sert un fichier public.
   * Refuse les fichiers privés.
   *
   * @deprecated Utiliser serve() à la place.
   */
  public function servePublicFile(Files|int $data): BinaryFileResponse {
    $file = $this->findFileOrFail($data);
    
    if ($file->isPrivateFile()) {
      throw new AccessDeniedHttpException('Ce fichier est privé.');
    }
    
    return $this->createBinaryResponse($file);
  }
  
  /**
   * Sert un fichier privé (vérifie les droits d'accès).
   *
   * @deprecated Utiliser serve() à la place.
   */
  public function servePrivateFile(int $fileId): BinaryFileResponse {
    $file = $this->findFileOrFail($fileId);
    
    if (! $file->isPrivateFile()) {
      throw new NotFoundHttpException('Ce fichier n\'est pas privé.');
    }
    
    $this->checkAccess($file);
    
    return $this->createBinaryResponse($file);
  }
  
  /**
   * Retourne le chemin absolu sur le disque d'un fichier.
   *
   * Utilise Vich StorageInterface pour résoudre le chemin de manière fiable
   * (fonctionne pour public ET privé, sans deviner /public).
   */
  public function resolvePath(Files|int $data): string {
    $file = $this->findFileOrFail($data);
    
    if ($file->isPrivateFile()) {
      $this->checkAccess($file);
    }
    
    $fieldName = $file->isPrivateFile() ? 'privateFile' : 'publicFile';
    $fullPath = $this->storage->resolvePath($file, $fieldName);
    
    if ($fullPath === null) {
      throw new NotFoundHttpException('Fichier introuvable.');
    }
    if (! is_file($fullPath)) {
      throw new NotFoundHttpException('Fichier introuvable sur le disque.');
    }
    if (! is_readable($fullPath)) {
      throw new AccessDeniedHttpException('Fichier illisible.');
    }
    
    return $fullPath;
  }
  
  /**
   * Retourne une miniature pour une image publique.
   *
   * Refuse les fichiers privés (nécessiterait une route dédiée signée).
   */
  public function getThumbnail(Files|int $data, string $filter = self::DEFAULT_THUMBNAIL_FILTER): ?string {
    $file = $this->findFileOrFail($data);
    
    if ($file->getMediaType() !== 'image') {
      return null;
    }
    if ($file->isPrivateFile()) {
      return null;
    }
    
    $path = $this->uploaderHelper->asset($file, 'publicFile');
    if ($path === null) {
      return null;
    }
    
    try {
      return $this->imagineCacheManager->getBrowserPath($path, $filter);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Thumbnail generation failed', [
        'fileId' => $file->getId(),
        'filter' => $filter,
        'exception' => $e
      ]);
      return $path;
    }
  }
  
  /**
   * Retourne l'URL publique d'un fichier, ou null si privé.
   */
  public function getPublicUrl(Files|int $data): ?string {
    $file = $this->findFileOrFail($data);
    
    if ($file->isPrivateFile()) {
      return null;
    }
    
    return $this->uploaderHelper->asset($file, 'publicFile');
  }
  
  /**
   * Retourne l'icône FontAwesome correspondant au type de média.
   *
   * @deprecated Couplage à FontAwesome. À déplacer dans une extension Twig.
   */
  public function getFileIcon(Files|int $data): string {
    $file = $this->findFileOrFail($data);
    return $this->resolveIcon($file->getMediaType());
  }
  
  // ─────────────────────────────────────────────────────────────
  // Privé
  // ─────────────────────────────────────────────────────────────
  
  /**
   * Formate les données d'un fichier en tableau.
   *
   * @return array<string, mixed>
   */
  private function formatFileData(Files $file, string $filter): array {
    $mediaType = $file->getMediaType();
    $isPrivate = $file->isPrivateFile();
    
    $url = null;
    $thumbnail = null;
    
    if (! $isPrivate) {
      $path = $this->uploaderHelper->asset($file, 'publicFile');
      $url = $path;
      
      if ($mediaType === 'image' && $path !== null) {
        try {
          $thumbnail = $this->imagineCacheManager->getBrowserPath($path, $filter);
        }
        catch (\Throwable $e) {
          $this->logger->warning('Thumbnail generation failed', [
            'fileId' => $file->getId(),
            'filter' => $filter,
            'exception' => $e
          ]);
          $thumbnail = $path;
        }
      }
    }
    
    return [
      'id' => $file->getId(),
      'fileName' => $file->getOriginalName() ?? $file->getFileName(),
      'url' => $url,
      'thumbnail' => $thumbnail,
      'type' => $mediaType,
      'mimeType' => $file->getMimeType(),
      'sizeBytes' => $file->getFileSize(),
      'sizeFormatted' => $this->formatFileSize($file->getFileSize()),
      'icon' => $this->resolveIcon($mediaType),
      'isPrivate' => $isPrivate
    ];
  }
  
  /**
   * Crée une BinaryFileResponse avec les bons headers.
   */
  private function createBinaryResponse(Files $file, bool $forceDownload = false): BinaryFileResponse {
    $fieldName = $file->isPrivateFile() ? 'privateFile' : 'publicFile';
    $fullPath = $this->storage->resolvePath($file, $fieldName);
    
    if ($fullPath === null || ! is_file($fullPath)) {
      throw new NotFoundHttpException('Fichier introuvable sur le disque.');
    }
    
    $response = new BinaryFileResponse($fullPath);
    
    if ($file->getMimeType() !== null) {
      $response->headers->set('Content-Type', $file->getMimeType());
    }
    
    $disposition = $forceDownload ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE;
    
    $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition($disposition, $file->getOriginalName() ?? 'file', $file->getFileName() ?? 'file'));
    
    $response->setAutoEtag();
    $response->setAutoLastModified();
    
    if ($file->isPrivateFile()) {
      $response->setPrivate();
      $response->setMaxAge(0);
    }
    else {
      $response->setPublic();
      $response->setMaxAge(self::PUBLIC_CACHE_MAX_AGE);
      $response->setImmutable();
    }
    
    return $response;
  }
  
  /**
   * Vérifie les droits d'accès au fichier privé.
   *
   * Règle : ROLE_ADMIN ou propriétaire du fichier.
   */
  private function checkAccess(Files $file): void {
    if ($this->authorizationChecker->isGranted('ROLE_ADMIN')) {
      return;
    }
    
    $user = $this->security->getUser();
    
    // On ne modifie pas OwnerTrait, donc on garde la garde null ici.
    if (! $user instanceof BaseUser) {
      throw new AccessDeniedHttpException('Authentification requise.');
    }
    if ($user->getId() === null || ! $file->isOwner($user)) {
      throw new AccessDeniedHttpException('Accès refusé.');
    }
  }
  
  /**
   * Trouve un fichier ou lance une exception.
   */
  private function findFileOrFail(Files|int $data): Files {
    if ($data instanceof Files) {
      return $data;
    }
    
    $file = $this->filesRepository->find($data);
    if ($file === null) {
      throw new NotFoundHttpException(sprintf('Fichier #%d introuvable.', $data));
    }
    
    return $file;
  }
  
  private function resolveIcon(string $type): string {
    return match ($type) {
      'image' => 'fa-file-image',
      'pdf' => 'fa-file-pdf',
      'archive' => 'fa-file-zipper',
      'document' => 'fa-file-lines',
      'audio' => 'fa-file-audio',
      'video' => 'fa-file-video',
      default => 'fa-file'
    };
  }
  
  private function formatFileSize(?int $bytes): string {
    if ($bytes === null || $bytes <= 0) {
      return '0 B';
    }
    
    $units = [
      'B',
      'KB',
      'MB',
      'GB',
      'TB'
    ];
    $i = (int) floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    
    return round($bytes / (1024 ** $i), 1) . ' ' . $units[$i];
  }
}