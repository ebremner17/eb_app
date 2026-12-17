<?php

/**
 * @file
 * Post-update functions for EB App.
 */

use Drupal\Core\Config\FileStorage;
use Drupal\user\Entity\Role;

/**
 * Adds the "App User" role: the app's Schedule and School tabs only.
 */
function eb_app_post_update_add_app_user_role() {
  if (Role::load('app_user')) {
    return t('The App User role already exists.');
  }

  $path = \Drupal::service('extension.list.module')->getPath('eb_app') . '/config/optional';
  $data = (new FileStorage($path))->read('user.role.app_user');

  // Keep only permissions that exist on this site, e.g. drop the school
  // schedule permission when that module is not enabled. Saving a role with
  // an unknown permission throws an exception.
  $available = \Drupal::service('user.permissions')->getPermissions();
  $data['permissions'] = array_values(array_filter(
    $data['permissions'],
    fn(string $permission) => isset($available[$permission]),
  ));

  Role::create($data)->save();
  return t('Added the App User role.');
}
