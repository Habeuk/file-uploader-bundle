<?php
namespace Habeuk\FileUploaderBundle\Naming;

use Habeuk\FileUploaderBundle\Entity\Files;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\String\Slugger\SluggerInterface;
use Vich\UploaderBundle\Mapping\PropertyMapping;
use Vich\UploaderBundle\Naming\NamerInterface;
use Vich\UploaderBundle\Naming\Polyfill\FileExtensionTrait;

/**
 * Génère un nom de fichier unique, lisible et daté pour l'entité Files.
 *
 * Format : {slug}-{YYYYMM}-{suffixe-aléatoire}.{ext}
 * Exemple : photo-202612-a3f9b2c1.jpg
 *
 * Le fuseau horaire utilisé est celui de l'application (php.ini / date_default_timezone_set).
 * Le sous-dossier (YYYY-MM) est géré par FilesDirectoryNamer.
 *
 * @implements NamerInterface<Files>
 */
class FilesSlugNamer implements NamerInterface {
  
  use FileExtensionTrait;
  
  private const RANDOM_SUFFIX_BYTES = 4;
  
  // 8 hex chars → collision ~1/4 milliards
  private const MAX_BASENAME_LENGTH = 180;
  
  public function __construct(private readonly SluggerInterface $slugger, private readonly ClockInterface $clock) {}
  
  public function name($object, PropertyMapping $mapping): string {
    $file = $mapping->getFile($object);
    if (! $file instanceof File) {
      throw new \InvalidArgumentException('Le mapping ne contient pas de fichier valide.');
    }
    
    $basename = $this->buildBasename($file);
    $datePart = $this->clock->now()->format('Ym'); // 202612 (fuseau app)
    $suffix = bin2hex(random_bytes(self::RANDOM_SUFFIX_BYTES));
    $extension = $this->getExtension($file);
    
    return $extension !== null ? sprintf('%s-%s-%s.%s', $basename, $datePart, $suffix, $extension) : sprintf('%s-%s-%s', $basename, $datePart, $suffix);
  }
  
  private function buildBasename(File $file): string {
    $originalName = $file->getClientOriginalName();
    $basename = substr(pathinfo($originalName, PATHINFO_FILENAME), 0, self::MAX_BASENAME_LENGTH);
    $basename = $this->slugger->slug($basename, '-', 'fr')
      ->lower()
      ->toString();
    
    return $basename === '' ? 'file' : $basename;
  }
}