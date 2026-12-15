<?php
namespace Habeuk\FileUploaderBundle\Form\Type;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Habeuk\FileUploaderBundle\Entity\Files;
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
  
  public function __construct(private readonly EntityManagerInterface $em, private readonly CsrfTokenManagerInterface $csrfTokenManager,
    private readonly Security $security) {}
  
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
      'required_message' => 'Veuillez sélectionner un fichier'
    ]);
    
    $resolver->setAllowedTypes('max_size', 'string');
    $resolver->setAllowedTypes('mime_types', 'array');
    $resolver->setAllowedTypes('private_file', 'bool');
    $resolver->setAllowedTypes('preview_template', [
      'string',
      'null'
    ]);
  }
  
  public function buildForm(FormBuilderInterface $builder, array $options): void {
    $isMultiple = (bool) $options['multiple'];
    $isRequired = (bool) $options['required'];
    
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
    
    $builder->addModelTransformer(new CallbackTransformer(fn (mixed $modelData): array => $this->transformToView($modelData), fn (mixed $viewData): mixed => $this->reverseTransformToModel($viewData, $isMultiple)));
  }
  
  /**
   * Transforme la valeur modèle (Files|Collection|null) en vue (array).
   *
   * @return array{fids: string|null, files: list<Files>}
   */
  public function transformToView(mixed $datas): array {
    if ($datas === null || $datas === []) {
      return [
        'fids' => null,
        'files' => []
      ];
    }
    
    if ($datas instanceof Files) {
      if ($datas->getId() === null) {
        return [
          'fids' => null,
          'files' => []
        ];
      }
      return [
        'fids' => json_encode([
          $datas->getId()
        ]),
        'files' => [
          $datas
        ]
      ];
    }
    
    if ($datas instanceof \Doctrine\ORM\PersistentCollection || $datas instanceof \Doctrine\Common\Collections\Collection) {
      $fids = [];
      $files = [];
      foreach ($datas as $file) {
        if ($file instanceof Files && $file->getId() !== null) {
          $fids[] = $file->getId();
          $files[] = $file;
        }
      }
      return [
        'fids' => $fids === [] ? null : json_encode($fids),
        'files' => $files
      ];
    }
    
    throw new \UnexpectedValueException(sprintf('Type de données inattendu : %s', get_debug_type($datas)));
  }
  
  /**
   * Transforme la valeur vue (array) en modèle (Files|Collection|null).
   *
   * Filtre les fichiers selon les droits de l'utilisateur courant :
   * - admin : tous les fichiers
   * - authentifié : publics + ses propres fichiers privés
   * - anonyme : publics uniquement
   */
  public function reverseTransformToModel(mixed $data, bool $isMultiple): mixed {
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
    
    if ($isMultiple) {
      return new ArrayCollection($files);
    }
    
    return $files[0] ?? null;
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
    $view->vars['multiple'] = $options['multiple'];
    $view->vars['text_display_upload'] = $options['text_display_upload'];
  }
  
  public function getBlockPrefix(): string {
    return 'files_upload_js';
  }
}