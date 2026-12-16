<?php
declare(strict_types = 1);
namespace Habeuk\FileUploaderBundle\Service;

use Habeuk\FileUploaderBundle\Entity\Files;
use Habeuk\FileUploaderBundle\Enum\AllowedMimeType;
use Habeuk\HbkSymfony\Shared\Doctrine\BaseUser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class FileUploader {
  
  private const ALLOWED_FIELDS = [
    'type',
    'description'
  ];
  
  private const MAX_SIZE = '25M';
  
  public function __construct(private readonly EntityManagerInterface $em, private readonly ValidatorInterface $validator) {}
  
  /**
   * Crée et persiste une entité Files à partir d'un UploadedFile.
   *
   * @param array<string, mixed> $metadata Champs autorisés : type, description
   * @param list<AllowedMimeType>|null $allowedMimeTypes Restreint les types autorisés (null = DEFAULT_VALUES)
   *       
   * @throws BadRequestHttpException si le fichier est invalide
   * @throws AccessDeniedHttpException si l'utilisateur n'a pas le droit
   */
  public function upload(UploadedFile $file, bool $private, ?BaseUser $owner = null, array $metadata = [], ?array $allowedMimeTypes = null): Files {
    $allowedMimeTypes ??= array_map(static fn (string $mime) => AllowedMimeType::from($mime), AllowedMimeType::DEFAULT_VALUES);
    
    if ($allowedMimeTypes === []) {
      throw new BadRequestHttpException('Aucun type de fichier autorisé.');
    }
    
    $this->validate($file, $private, $owner, $allowedMimeTypes);
    
    $entity = new Files();
    if ($owner !== null) {
      $entity->setOwner($owner);
    }
    $entity->setPrivateAccess($private);
    
    if ($private) {
      $entity->setPrivateFile($file);
    }
    else {
      $entity->setPublicFile($file);
    }
    
    foreach (self::ALLOWED_FIELDS as $field) {
      if (! array_key_exists($field, $metadata)) {
        continue;
      }
      $setter = 'set' . ucfirst($field);
      if (method_exists($entity, $setter)) {
        $entity->$setter($metadata[$field]);
      }
    }
    
    $this->em->persist($entity);
    $this->em->flush();
    
    if ($entity->getMediaType() === 'video') {
      $fieldName = $private ? 'privateFile' : 'publicFile';
      $videoPath = $this->storage->resolvePath($entity, $fieldName);
      
      if ($videoPath !== null) {
        // La miniature est stockée à côté de la vidéo, avec l'extension .jpg
        $thumbPath = preg_replace('/\.[^.]+$/', '.jpg', $videoPath);
        
        $this->thumbnailGenerator->generate($videoPath, $thumbPath);
        // La miniature est maintenant sur le disque.
        // Pour l'afficher, FileAccessService la retrouvera via le même calcul de chemin.
      }
    }
    return $entity;
  }
  
  /**
   * Valide le fichier avant persistance.
   *
   * @param list<AllowedMimeType> $allowedMimeTypes
   */
  private function validate(UploadedFile $file, bool $private, ?BaseUser $owner, array $allowedMimeTypes): void {
    if (! $file->isValid()) {
      throw new BadRequestHttpException($file->getErrorMessage());
    }
    
    if ($private && $owner === null) {
      throw new AccessDeniedHttpException('Un fichier privé doit avoir un propriétaire.');
    }
    
    $mimeValues = array_map(static fn (AllowedMimeType $c) => $c->value, $allowedMimeTypes);
    $extensions = AllowedMimeType::extensionsFor($allowedMimeTypes);
    
    $constraints = [
      new Assert\File(maxSize: self::MAX_SIZE, extensions: $extensions, extensionsMessage: 'Extension de fichier non autorisée.', mimeTypes: $mimeValues, mimeTypesMessage: 'Type de fichier non autorisé.', maxSizeMessage: 'Fichier trop lourd ({{ size }} {{ suffix }}). Maximum : {{ limit }} {{ suffix }}.')
    ];
    
    $violations = $this->validator->validate($file, $constraints);
    if ($violations->count() > 0) {
      throw new BadRequestHttpException((string) $violations->get(0)->getMessage());
    }
  }
}