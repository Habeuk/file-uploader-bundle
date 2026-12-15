<?php
declare(strict_types = 1);
namespace Habeuk\FileUploaderBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Habeuk\FileUploaderBundle\Entity\Files;
use Habeuk\FileUploaderBundle\Enum\AllowedMimeType;
use Habeuk\FileUploaderBundle\Service\FileAccessService;
use Habeuk\FileUploaderBundle\Service\FileUploader;
use Habeuk\HbkSymfony\Shared\Doctrine\BaseUser;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class UploadFilesController extends AbstractController {
  
  private const CSRF_TOKEN_ID = 'files_upload_js';
  
  public function __construct(private readonly FileAccessService $fileAccess, private readonly FileUploader $fileUploader,
    private readonly LoggerInterface $logger) {}
  
  /**
   * Upload d'image pour CKEditor.
   *
   * Format de retour CKEditor 4 : {"uploaded": 1, "url": "..."} ou {"uploaded": 0, "error": {"message": "..."}}
   * Format de retour CKEditor 5 : {"url": "..."} ou {"error": {"message": "..."}}
   */
  #[Route('/image/upload', name: 'file_uploader_bundle_ckeditor', methods: [
    'POST'
  ])]
  #[IsGranted('ROLE_ADMIN')]
  public function imageUploadCkeditor(Request $request, CsrfTokenManagerInterface $csrfTokenManager): JsonResponse {
    $token = (string) $request->request->get('_token_csrf', '');
    if (! $csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
      return $this->json([
        'uploaded' => 0,
        'error' => [
          'message' => 'Token CSRF invalide.'
        ]
      ], Response::HTTP_BAD_REQUEST);
    }
    
    $file = $request->files->get('upload');
    if (! $file instanceof UploadedFile || ! $file->isValid()) {
      return $this->json([
        'uploaded' => 0,
        'error' => [
          'message' => 'Aucun fichier valide reçu.'
        ]
      ], Response::HTTP_BAD_REQUEST);
    }
    
    $user = $this->getUser();
    $owner = $user instanceof BaseUser ? $user : null;
    
    try {
      $entity = $this->fileUploader->upload(file: $file, private: false, owner: $owner, metadata: [
        'type' => 'ckeditor'
      ], allowedMimeTypes: AllowedMimeType::images());
    }
    catch (\Throwable $e) {
      $this->logger->error('CKEditor image upload failed', [
        'exception' => $e
      ]);
      return $this->json([
        'uploaded' => 0,
        'error' => [
          'message' => 'Échec de l\'upload.'
        ]
      ], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
    
    $data = $this->fileAccess->getFileData($entity);
    
    return $this->json([
      'uploaded' => 1,
      'fileName' => $entity->getOriginalName(),
      'url' => $data['url']
    ]);
  }
  
  /**
   * Upload de fichiers (public ou privé) via le widget JS.
   *
   * Retourne un tableau de données formatées par FileAccessService::getFileData().
   */
  #[Route('/file-uploader-bundle/upload/files', name: 'file_uploader_bundle_files', methods: [
    'POST'
  ])]
  #[IsGranted('IS_AUTHENTICATED_FULLY')]
  public function createFiles(Request $request, CsrfTokenManagerInterface $csrfTokenManager): JsonResponse {
    $token = (string) $request->request->get('_token_csrf', '');
    if (! $csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
      return $this->json([
        'error' => 'Token CSRF invalide.'
      ], Response::HTTP_BAD_REQUEST);
    }
    
    $storeType = $request->query->get('store_type', 'public');
    if (! in_array($storeType, [
      'public',
      'private'
    ], true)) {
      return $this->json([
        'error' => 'store_type invalide.'
      ], Response::HTTP_BAD_REQUEST);
    }
    
    $isPrivate = $storeType === 'private';
    if ($isPrivate && ! $this->isGranted('ROLE_ADMIN')) {
      return $this->json([
        'error' => 'Accès refusé pour les fichiers privés.'
      ], Response::HTTP_FORBIDDEN);
    }
    
    $user = $this->getUser();
    $owner = $user instanceof BaseUser ? $user : null;
    
    // Récupère les fichiers et métadonnées
    $files = $request->files->all('entities');
    $metadata = $request->request->all('entities');
    
    $datas = [];
    foreach ($files as $index => $fileData) {
      $file = $fileData['file'] ?? null;
      if (! $file instanceof UploadedFile || ! $file->isValid()) {
        continue;
      }
      
      try {
        $entity = $this->fileUploader->upload(file: $file, private: $isPrivate, owner: $owner, metadata: $metadata[$index] ?? []);
        $datas[] = $this->fileAccess->getFileData($entity);
      }
      catch (\Throwable $e) {
        $this->logger->error('File upload failed', [
          'index' => $index,
          'exception' => $e
        ]);
        return $this->json([
          'error' => 'Échec de l\'upload : ' . $e->getMessage()
        ], Response::HTTP_BAD_REQUEST);
      }
    }
    
    return $this->json($datas);
  }
}