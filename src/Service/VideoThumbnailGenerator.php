<?php
declare(strict_types = 1);
namespace Habeuk\FileUploaderBundle\Service;

use FFMpeg\Coordinate\TimeCode;
use FFMpeg\FFMpeg;
use Psr\Log\LoggerInterface;

class VideoThumbnailGenerator {
  
  private const DEFAULT_TIMESTAMP = 1;
  
  // seconde où extraire la frame
  public function __construct(private readonly LoggerInterface $logger, private readonly string $ffmpegBinary = 'ffmpeg',
    private readonly string $ffprobeBinary = 'ffprobe', private readonly int $timeout = 60) {}
  
  /**
   * Génère une miniature JPG à partir d'une vidéo.
   *
   * @param string $videoPath Chemin absolu de la vidéo source
   * @param string $outputPath Chemin absolu de la miniature à générer
   * @param int $seconds Timestamp (en secondes) où extraire la frame
   *       
   * @return string|null Chemin de la miniature générée, ou null en cas d'échec
   */
  public function generate(string $videoPath, string $outputPath, int $seconds = self::DEFAULT_TIMESTAMP): ?string {
    if (! is_file($videoPath)) {
      $this->logger->warning('VideoThumbnailGenerator: vidéo introuvable', [
        'path' => $videoPath
      ]);
      return null;
    }
    
    try {
      $ffmpeg = FFMpeg::create([
        'ffmpeg.binaries' => $this->ffmpegBinary,
        'ffprobe.binaries' => $this->ffprobeBinary,
        'timeout' => $this->timeout
      ], $this->logger);
      
      $video = $ffmpeg->open($videoPath);
      $frame = $video->frame(TimeCode::fromSeconds($seconds));
      $frame->save($outputPath, false, true); // overwrite = true
      
      if (! is_file($outputPath)) {
        $this->logger->warning('VideoThumbnailGenerator: échec de génération', [
          'video' => $videoPath,
          'output' => $outputPath
        ]);
        return null;
      }
      
      return $outputPath;
    }
    catch (\Throwable $e) {
      $this->logger->error('VideoThumbnailGenerator: exception', [
        'video' => $videoPath,
        'exception' => $e
      ]);
      return null;
    }
  }
}