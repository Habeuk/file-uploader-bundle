<?php
namespace Habeuk\FileUploaderBundle\Form\Type;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Habeuk\FileUploaderBundle\Entity\Files;
use Habeuk\FileUploaderBundle\Service\FileAccessService;
use Habeuk\HbkSymfony\Shared\Doctrine\BaseUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 *
 * @author stephane
 * @extends AbstractType<mixed>
 */
class FilesUploadJsType extends AbstractType {

  /**
   * Longueur maximale de Files::$description (colonne VARCHAR(255)).
   */
  private const DESCRIPTION_MAX_LENGTH = 255;

  public function __construct(private readonly EntityManagerInterface $em, private readonly CsrfTokenManagerInterface $csrfTokenManager,
    private readonly Security $security, private readonly FileAccessService $fileAccess) {}

  public function configureOptions(OptionsResolver $resolver): void {
    $resolver->setDefaults([
      'required' => false,
      'multiple' => false,
      'max_size' => '10M',
      'type' => 'document',
      'private_file' => false,
      'mime_types' => [
        'image/*'
      ],
      'preview_template' => null,
      'text_display_upload' => 'Drag & drop files here or click to browse',
      'required_message' => 'Veuillez sélectionner un fichier',
      // Saisie d'une description par fichier, stockée dans Files::$description
      // (ex. : texte alternatif des images). Désactivée par défaut.
      'with_description' => false,
      'description_label' => 'Texte alternatif',
      'description_placeholder' => 'Décrivez l\'image'
    ]);

    $resolver->setAllowedTypes('max_size', 'string');
    $resolver->setAllowedTypes('mime_types', 'array');
    $resolver->setAllowedTypes('private_file', 'bool');
    $resolver->setAllowedTypes('preview_template', [
      'string',
      'null'
    ]);
    $resolver->setAllowedTypes('with_description', 'bool');
    $resolver->setAllowedTypes('description_label', 'string');
    $resolver->setAllowedTypes('description_placeholder', 'string');
  }

  public function buildForm(FormBuilderInterface $builder, array $options): void {
    $isMultiple = (bool) $options['multiple'];
    $isRequired = (bool) $options['required'];
    $withDescription = (bool) $options['with_description'];

    $constraints = [];
    if ($isRequired) {
      $constraints = [
        new Assert\NotBlank(message: $options['required_message']),
        new Assert\Callback(function (mixed $value, ExecutionContextInterface $context) use ($options): void {
          $decoded = is_string($value) ? json_decode($value, true) : null;
          if (! is_array($decoded) || $decoded === []) {
            $context->buildViolation($options['required_message'])->addViolation();
          }
        })
      ];
    }

    $builder->add('fids', HiddenType::class, [
      'constraints' => $constraints,
      'attr' => [
        'class' => 'files-upload-js-input',
        'data-max-size' => $options['max_size'],
        'data-mime-types' => implode(',', $options['mime_types']),
        'data-multiple' => $isMultiple ? 'true' : 'false',
        'data-type' => $options['type'],
        'data-private-file' => $options['private_file'] ? 'true' : 'false'
      ]
    ]);

    if ($withDescription) {
      // Map JSON {"<fid>": "<description>"}, synchronisée par le widget JS.
      $builder->add('descriptions', HiddenType::class, [
        'attr' => [
          'class' => 'files-upload-js-descriptions'
        ]
      ]);
    }

    $builder->addModelTransformer(new CallbackTransformer(fn (mixed $modelData): array => $this->transformToView($modelData, $withDescription), fn (mixed $viewData): mixed => $this->reverseTransformToModel($viewData, $isMultiple, $withDescription)));
  }

  /**
   * Transforme la valeur modèle (Files|Collection|null) en vue (array).
   *
   * @return array{fids: string|null, files: list<Files>, descriptions?: string}
   */
  public function transformToView(mixed $datas, bool $withDescription = false): array {
    $files = $this->normalizeFiles($datas);
    $view = [
      'fids' => $files === [] ? null : json_encode(array_map(static fn (Files $file): ?int => $file->getId(), $files)),
      'files' => $files
    ];
    if ($withDescription) {
      $descriptions = [];
      foreach ($files as $file) {
        $descriptions[(string) $file->getId()] = $file->getDescription() ?? '';
      }
      $view['descriptions'] = json_encode((object) $descriptions);
    }
    return $view;
  }

  /**
   * Transforme la valeur vue (array) en modèle (Files|Collection|null).
   *
   * Filtre les fichiers selon les droits de l'utilisateur courant :
   * - admin : tous les fichiers
   * - authentifié : publics + ses propres fichiers privés
   * - anonyme : publics uniquement
   *
   * Si `with_description` est actif, applique aux fichiers liés les
   * descriptions saisies dans le widget.
   */
  public function reverseTransformToModel(mixed $data, bool $isMultiple, bool $withDescription = false): mixed {
    if (! is_array($data) || ! isset($data['fids']) || $data['fids'] === null || $data['fids'] === '') {
      return $isMultiple ? new ArrayCollection() : null;
    }

    $fids = json_decode($data['fids'], true);
    if (! is_array($fids) || $fids === []) {
      return $isMultiple ? new ArrayCollection() : null;
    }

    // Normalise en liste d'entiers
    $fids = array_values(array_filter(array_map(static fn ($v) => is_numeric($v) ? (int) $v : null, $fids), static fn ($v) => $v !== null));

    if ($fids === []) {
      return $isMultiple ? new ArrayCollection() : null;
    }

    $files = $this->findAccessibleFiles($fids);

    if ($withDescription) {
      $this->applyDescriptions($files, $data['descriptions'] ?? null);
    }

    if ($isMultiple) {
      return new ArrayCollection($files);
    }

    return $files[0] ?? null;
  }

  /**
   * Normalise la valeur modèle en liste de fichiers persistés.
   *
   * @return list<Files>
   */
  private function normalizeFiles(mixed $datas): array {
    if ($datas === null || $datas === []) {
      return [];
    }

    if ($datas instanceof Files) {
      return $datas->getId() === null ? [] : [
        $datas
      ];
    }

    if ($datas instanceof \Doctrine\Common\Collections\Collection) {
      $files = [];
      foreach ($datas as $file) {
        if ($file instanceof Files && $file->getId() !== null) {
          $files[] = $file;
        }
      }
      return $files;
    }

    throw new \UnexpectedValueException(sprintf('Type de données inattendu : %s', get_debug_type($datas)));
  }

  /**
   * Applique les descriptions saisies dans le widget.
   * Seuls les fichiers effectivement liés (et accessibles) sont modifiés.
   *
   * @param list<Files> $files
   */
  private function applyDescriptions(array $files, mixed $raw): void {
    $descriptions = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (! is_array($descriptions)) {
      return;
    }
    foreach ($files as $file) {
      $key = (string) $file->getId();
      if (! array_key_exists($key, $descriptions) || ! is_scalar($descriptions[$key])) {
        continue;
      }
      $description = trim(strip_tags((string) $descriptions[$key]));
      $description = mb_substr($description, 0, self::DESCRIPTION_MAX_LENGTH);
      $file->setDescription($description === '' ? null : $description);
    }
  }

  /**
   * Récupère les fichiers que l'utilisateur courant peut lier.
   *
   * @param list<int> $fids
   * @return list<Files>
   */
  private function findAccessibleFiles(array $fids): array {
    $qb = $this->em->createQueryBuilder()
      ->select('f')
      ->from(Files::class, 'f')
      ->where('f.id IN (:ids)')
      ->setParameter('ids', $fids)
      ->orderBy('f.id', 'DESC');

    // Admin : accès total
    if ($this->security->isGranted('ROLE_ADMIN')) {
      return $qb->getQuery()->getResult();
    }

    $user = $this->security->getUser();

    // Anonyme ou authentifié : publics + (si authentifié) ses propres privés
    if ($user instanceof BaseUser && $user->getId() !== null) {
      $qb->andWhere('f.privateAccess = false OR f.owner = :user')->setParameter('user', $user);
    }
    else {
      // Anonyme : publics uniquement
      $qb->andWhere('f.privateAccess = false');
    }

    return $qb->getQuery()->getResult();
  }

  public function buildView(FormView $view, FormInterface $form, array $options): void {
    parent::buildView($view, $form, $options);
    $view->vars['attr']['class'] = 'files-upload-js-container';
    $view->vars['attr']['data-max-size'] = $options['max_size'];
    $view->vars['attr']['data-mime-types'] = implode(',', $options['mime_types']);
    $view->vars['attr']['data-type'] = $options['type'];
    $view->vars['attr']['data-csrf-token'] = $this->csrfTokenManager->getToken('files_upload_js')->getValue();
    $view->vars['attr']['data-private-file'] = $options['private_file'] ? 'true' : 'false';
    $view->vars['attr']['data-multiple'] = $options['multiple'] ? 'true' : 'false';
    $view->vars['attr']['data-with-description'] = $options['with_description'] ? 'true' : 'false';
    $view->vars['attr']['data-description-label'] = $options['description_label'];
    $view->vars['attr']['data-description-placeholder'] = $options['description_placeholder'];
    $view->vars['attr']['data-previews'] = json_encode($this->buildPreviews($form->getData()));
    $view->vars['multiple'] = $options['multiple'];
    $view->vars['with_description'] = $options['with_description'];
    $view->vars['text_display_upload'] = $options['text_display_upload'];
  }

  /**
   * Miniatures initiales (édition d'une entité existante), lues par le widget JS.
   *
   * @return list<array{id: int|null, name: string, thumbnail: string|null, description: string}>
   */
  private function buildPreviews(mixed $datas): array {
    $previews = [];
    try {
      $files = $this->normalizeFiles($datas);
    }
    catch (\UnexpectedValueException) {
      return [];
    }
    foreach ($files as $file) {
      try {
        $fileData = $this->fileAccess->getFileData($file);
      }
      catch (\Throwable) {
        continue;
      }
      $previews[] = [
        'id' => $file->getId(),
        'name' => (string) ($fileData['fileName'] ?? ''),
        'thumbnail' => $fileData['thumbnail'] ?? $fileData['url'] ?? null,
        'description' => $file->getDescription() ?? ''
      ];
    }
    return $previews;
  }

  public function getBlockPrefix(): string {
    return 'files_upload_js';
  }
}
