<?php

namespace Drupal\eb_app\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Url;
use Drupal\eb_app\AppContent;
use Drupal\eb_app\AppException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the /app page, its manifest and its small JSON API.
 */
class AppController extends ControllerBase {

  public function __construct(
    protected AppContent $content,
    protected ModuleExtensionList $modules,
  ) {}

  public static function create(ContainerInterface $container) {
    return new static($container->get('eb_app.content'), $container->get('extension.list.module'));
  }

  protected function assetBase(): string {
    return base_path() . $this->modules->getPath('eb_app') . '/assets';
  }

  /**
   * The app itself: one HTML page with its own styles and script.
   */
  public function app(Request $request): Response {
    $user = $this->currentUser();
    if ($user->isAnonymous()) {
      return new RedirectResponse(Url::fromRoute('user.login', [], ['query' => ['destination' => '/app']])->toString());
    }
    if (!$user->hasPermission('use eb app')) {
      return new Response('Your account is not allowed to use this app. Give it the "Use the EB App" permission.', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    // The School tab is optional: it needs the school_schedule module.
    $has_school = $this->moduleHandler()->moduleExists('school_schedule');

    $boot = [
      'user' => $user->getDisplayName(),
      'can' => [
        'post' => $this->entityTypeManager()->getAccessControlHandler('node')->createAccess('eb_blog', $user),
        'image' => $this->entityTypeManager()->getAccessControlHandler('media')->createAccess('image', $user),
        'schedule' => $user->hasPermission('access parenting schedule'),
        'school' => $has_school && $user->hasPermission('access school schedule'),
      ],
      'api' => [
        'token' => Url::fromRoute('system.csrftoken')->toString(),
        'post' => Url::fromRoute('eb_app.api_post')->toString(),
        'image' => Url::fromRoute('eb_app.api_image')->toString(),
        'images' => Url::fromRoute('eb_app.api_images')->toString(),
        'schedule' => Url::fromRoute('parenting_schedule.api')->toString(),
        'school' => $has_school ? Url::fromRoute('school_schedule.api')->toString() : NULL,
      ],
      'logout' => Url::fromRoute('user.logout')->toString(),
      'login' => Url::fromRoute('user.login', [], ['query' => ['destination' => '/app']])->toString(),
      'site' => $request->getSchemeAndHttpHost(),
    ];

    $html = file_get_contents($this->modules->getPath('eb_app') . '/assets/app.html');
    $html = strtr($html, [
      '__ASSETS__' => $this->assetBase(),
      '__MANIFEST__' => Url::fromRoute('eb_app.manifest')->toString(),
      // JSON inside <script>: escape < so nothing can close the tag.
      '__BOOT__' => json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES),
    ]);

    return new Response($html, 200, [
      'Content-Type' => 'text/html; charset=utf-8',
      'Cache-Control' => 'no-store, private',
      'X-Frame-Options' => 'DENY',
      'Referrer-Policy' => 'same-origin',
    ]);
  }

  /**
   * Web app manifest, so "Add to Home Screen" opens full screen.
   */
  public function manifest(): JsonResponse {
    $assets = $this->assetBase();
    $response = new JsonResponse([
      'name' => 'ericbremner.ca',
      'short_name' => 'Eric',
      'start_url' => '/app',
      'scope' => '/app',
      'display' => 'standalone',
      'background_color' => '#0b1f4b',
      'theme_color' => '#0b1f4b',
      'icons' => [
        ['src' => "$assets/icon-192.png", 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => "$assets/icon-512.png", 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => "$assets/icon-512.png", 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
      ],
    ]);
    $response->headers->set('Content-Type', 'application/manifest+json');
    $response->setPublic();
    $response->setMaxAge(86400);
    return $response;
  }

  public function createPost(Request $request): JsonResponse {
    return $this->run(fn() => $this->content->createBlogPost(json_decode($request->getContent(), TRUE) ?: []));
  }

  public function uploadImage(Request $request): JsonResponse {
    return $this->run(function () use ($request) {
      $file = $request->files->get('file');
      if (!$file || !$file->isValid()) {
        $err = $file ? $file->getErrorMessage() : 'No picture was received.';
        throw new AppException('Upload failed: ' . $err);
      }
      return $this->content->saveImage(
        file_get_contents($file->getPathname()),
        (string) $request->request->get('filename', $file->getClientOriginalName()),
        (string) $request->request->get('alt', ''),
        (string) $request->request->get('name', ''),
      );
    });
  }

  public function recentImages(Request $request): JsonResponse {
    return $this->run(fn() => ['images' => $this->content->recentImages((int) $request->query->get('limit', 24))]);
  }

  protected function run(callable $fn): JsonResponse {
    try {
      $response = new JsonResponse($fn());
    }
    catch (AppException $e) {
      $response = new JsonResponse(['message' => $e->getMessage()], $e->getStatus());
    }
    catch (\Throwable $e) {
      $this->getLogger('eb_app')->error('@msg', ['@msg' => $e->getMessage()]);
      $response = new JsonResponse(['message' => 'The site hit an error. Details are in the Drupal log.'], 500);
    }
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
