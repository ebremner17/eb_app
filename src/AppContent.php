<?php

namespace Drupal\eb_app;

use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\Page;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\Php as Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\Core\Utility\Token;
use Drupal\file\FileRepositoryInterface;
use Drupal\media\MediaInterface;

/**
 * Creates blog posts and images for the app. Every method checks access.
 */
class AppContent {

  const TEXT_COMPONENT = 'sdc.eb_components.title-html';
  const TEXT_FORMAT = 'eb_raw_html';
  const IMAGE_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
  ];
  const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountProxyInterface $currentUser,
    protected FileRepositoryInterface $fileRepository,
    protected FileSystemInterface $fileSystem,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected Token $token,
    protected TransliterationInterface $transliteration,
  ) {}

  /**
   * Creates an eb_blog node. eb_blog_node_presave() creates its Canvas page
   * and Blog Header; this then adds the text sections to that page.
   */
  public function createBlogPost(array $a): array {
    $access = $this->entityTypeManager->getAccessControlHandler('node')->createAccess('eb_blog', $this->currentUser, [], TRUE);
    if (!$access->isAllowed()) {
      throw new AppException('You do not have permission to create blog posts.', 403);
    }

    $title = trim((string) ($a['title'] ?? ''));
    $date = (string) ($a['date'] ?? '');
    if ($title === '') {
      throw new AppException('The title is empty.');
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
      throw new AppException('The date must be a real date.');
    }

    $blocks = $this->blocks((string) ($a['body_html'] ?? ''));
    if (!$blocks) {
      throw new AppException('The body is empty.');
    }

    // Text before the first <h2> is titled with the post title, like the
    // site's existing posts; each <h2> starts a new section.
    $sections = [];
    $current = ['title' => $title, 'html' => []];
    foreach ($blocks as [$tag, $text]) {
      if ($tag === 'h2') {
        if ($current['html'] || $sections) {
          $sections[] = $current;
        }
        $current = ['title' => $text, 'html' => []];
      }
      else {
        $current['html'][] = "<$tag>" . nl2br(Html::escape($text), FALSE) . "</$tag>";
      }
    }
    $sections[] = $current;
    $sections = array_values(array_filter($sections, fn($s) => $s['html']));

    $summary = trim((string) ($a['summary'] ?? ''));
    if ($summary === '') {
      foreach ($blocks as [$tag, $text]) {
        if ($tag === 'p') {
          $summary = mb_substr(preg_replace('/\s+/', ' ', $text), 0, 250);
          break;
        }
      }
    }

    $values = [
      'type' => 'eb_blog',
      'title' => $title,
      'uid' => $this->currentUser->id(),
      'status' => !empty($a['publish']),
      'field_eb_date' => $date,
      'field_eb_summary' => $summary,
    ];
    if (!empty($a['hero_media_id'])) {
      $media = $this->loadImage((int) $a['hero_media_id']);
      $values['field_eb_hero_image'] = $media->id();
      $values['field_eb_listing_image'] = $media->id();
    }

    $node = $this->entityTypeManager->getStorage('node')->create($values);
    $node->save();

    $page = $node->get('field_eb_canvas_page')->entity;
    if ($page instanceof Page && $sections) {
      $component = Component::load(self::TEXT_COMPONENT);
      if (!$component) {
        throw new AppException('The post was created, but the site has no "' . self::TEXT_COMPONENT . '" component for its text. Add the text in Canvas.', 500);
      }
      $tree = $page->get('components')->getValue();
      $uuid = new Uuid();
      foreach ($sections as $s) {
        $tree[] = [
          'parent_uuid' => NULL,
          'slot' => NULL,
          'uuid' => $uuid->generate(),
          'component_id' => self::TEXT_COMPONENT,
          'component_version' => $component->getActiveVersion(),
          'inputs' => json_encode([
            'html' => ['value' => implode('', $s['html']), 'format' => self::TEXT_FORMAT],
            'title' => $s['title'],
            'heading_level' => 'h3',
          ]),
          'label' => NULL,
        ];
      }
      $page->set('components', $tree);
      $page->save();
    }

    return [
      'nid' => (int) $node->id(),
      'title' => $node->label(),
      'published' => $node->isPublished(),
      'sections' => count($sections),
      'url' => $node->toUrl('canonical', ['absolute' => TRUE])->toString(),
      'edit_url' => $node->toUrl('edit-form', ['absolute' => TRUE])->toString(),
      'canvas_url' => $page instanceof Page
        ? Url::fromRoute('canvas.boot.entity', ['entity_type' => 'canvas_page', 'entity' => $page->id()], ['absolute' => TRUE])->toString()
        : NULL,
    ];
  }

  /**
   * Splits HTML into [tag, plain text] blocks, keeping only h2, h3 and p.
   */
  protected function blocks(string $html): array {
    $dom = Html::load($html);
    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body) {
      return [];
    }
    foreach (iterator_to_array($dom->getElementsByTagName('br')) as $br) {
      $br->parentNode->replaceChild($dom->createTextNode("\n"), $br);
    }
    $out = [];
    foreach ($body->childNodes as $n) {
      if ($n instanceof \DOMElement && in_array(strtolower($n->tagName), ['script', 'style', 'template', 'noscript'], TRUE)) {
        continue;
      }
      $tag = $n instanceof \DOMElement ? strtolower($n->tagName) : 'p';
      $tag = match ($tag) {
        'h1', 'h2' => 'h2',
        'h3', 'h4', 'h5', 'h6' => 'h3',
        default => 'p',
      };
      $text = trim(str_replace("\u{00A0}", ' ', $n->textContent));
      if ($text !== '') {
        $out[] = [$tag, $text];
      }
    }
    return $out;
  }

  /**
   * Saves an uploaded picture as Image media.
   */
  public function saveImage(string $data, string $filename, string $alt, string $name = ''): array {
    $access = $this->entityTypeManager->getAccessControlHandler('media')->createAccess('image', $this->currentUser, [], TRUE);
    if (!$access->isAllowed()) {
      throw new AppException('You do not have permission to add images.', 403);
    }
    $alt = trim($alt);
    if ($alt === '') {
      throw new AppException('Alt text is required: describe what is in the picture.');
    }
    if ($data === '') {
      throw new AppException('The picture is empty.');
    }
    if (strlen($data) > self::MAX_IMAGE_BYTES) {
      throw new AppException('The picture is larger than 10 MB.');
    }
    $info = @getimagesizefromstring($data);
    $mime = $info['mime'] ?? '';
    if (!isset(self::IMAGE_TYPES[$mime])) {
      throw new AppException('That file is not a JPEG, PNG, GIF or WebP picture.');
    }

    // Keep the person's file name, with the extension that matches the bytes.
    $base = pathinfo($filename, PATHINFO_FILENAME);
    $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', $this->transliteration->transliterate($base, 'en', '-'));
    $base = trim($base, '-.') ?: 'image-' . date('Ymd-His');
    $filename = mb_substr($base, 0, 100) . '.' . self::IMAGE_TYPES[$mime];

    $field = $this->entityTypeManager->getStorage('field_config')->load('media.image.field_media_image');
    $subdir = $field ? trim($this->token->replace((string) $field->getSetting('file_directory')), '/') : '';
    $scheme = $field ? $field->getFieldStorageDefinition()->getSetting('uri_scheme') : 'public';
    $dir = $scheme . '://' . $subdir;
    $this->fileSystem->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $file = $this->fileRepository->writeData($data, rtrim($dir, '/') . '/' . $filename, FileExists::Rename);
    $file->setOwnerId($this->currentUser->id());
    $file->setPermanent();
    $file->save();

    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => 'image',
      'name' => mb_substr(trim($name) ?: $alt, 0, 255),
      'uid' => $this->currentUser->id(),
      'status' => TRUE,
      'field_media_image' => [
        'target_id' => $file->id(),
        'alt' => mb_substr($alt, 0, 512),
        'width' => $info[0] ?? NULL,
        'height' => $info[1] ?? NULL,
      ],
    ]);
    $media->save();

    return $this->describeImage($media);
  }

  public function recentImages(int $limit): array {
    // Only the Media tab and the blog's hero picker use this list, so someone
    // who can do neither (e.g. a schedule-only account) gets nothing.
    $can_use = $this->entityTypeManager->getAccessControlHandler('media')->createAccess('image', $this->currentUser)
      || $this->entityTypeManager->getAccessControlHandler('node')->createAccess('eb_blog', $this->currentUser);
    if (!$can_use || !$this->currentUser->hasPermission('view media')) {
      throw new AppException('You do not have permission to use pictures in the app.', 403);
    }
    $storage = $this->entityTypeManager->getStorage('media');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('bundle', 'image')
      ->sort('created', 'DESC')
      ->range(0, max(1, min(60, $limit)))
      ->execute();
    return array_values(array_map([$this, 'describeImage'], $storage->loadMultiple($ids)));
  }

  protected function loadImage(int $id): MediaInterface {
    $media = $this->entityTypeManager->getStorage('media')->load($id);
    if (!$media instanceof MediaInterface || $media->bundle() !== 'image' || !$media->access('view', $this->currentUser)) {
      throw new AppException("That hero image (#$id) can't be used.");
    }
    return $media;
  }

  protected function describeImage(MediaInterface $media): array {
    $item = $media->get('field_media_image')->first();
    $file = $item?->entity;
    $url = $thumb = NULL;
    if ($file) {
      $url = $this->fileUrlGenerator->generateString($file->getFileUri());
      $styles = $this->entityTypeManager->getStorage('image_style');
      $style = $styles->load('medium') ?: $styles->load('thumbnail');
      $thumb = $style ? $this->fileUrlGenerator->transformRelative($style->buildUrl($file->getFileUri())) : $url;
    }
    return [
      'media_id' => (int) $media->id(),
      'name' => $media->label(),
      'alt' => $item?->alt,
      'url' => $url,
      'thumbnail_url' => $thumb,
      'created' => date('c', (int) $media->getCreatedTime()),
    ];
  }

}
