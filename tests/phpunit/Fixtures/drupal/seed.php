<?php

/**
 * @file
 * Fills the test site with marked values. Run it with "drush php:script".
 *
 * The first argument is a JSON map of the marks, keyed by "table.column", and by
 * "photo" for the uploaded file. The content is saved through Drupal, so a mark
 * also gets to every other place where Drupal copies the value.
 */

declare(strict_types=1);

use Drupal\comment\Entity\Comment;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;

/** @var array<int, string> $extra */
/** @var array<string, string> $marks */
$marks = json_decode($extra[0], TRUE, 512, JSON_THROW_ON_ERROR);

FieldStorageConfig::create(['entity_type' => 'user', 'field_name' => 'field_profile', 'type' => 'string_long'])->save();
FieldConfig::create(['entity_type' => 'user', 'bundle' => 'user', 'field_name' => 'field_profile', 'label' => 'Profile'])->save();

$user = User::create([
  'name' => 'editor',
  'mail' => $marks['users_field_data.mail'] . '@example.com',
  'init' => $marks['users_field_data.init'] . '@example.com',
  'status' => 1,
  'field_profile' => json_encode(['language' => 'en', 'contact' => ['phone' => $marks['user__field_profile.field_profile_value']]]),
]);
$user->save();
\Drupal::service('user.data')->set('sanitizer_test', $user->id(), 'delivery', ['method' => 'post', 'contact' => ['address' => $marks['users_data.value']]]);

// Drupal saves only the hash of a password, so the mark replaces it.
\Drupal::database()->update('users_field_data')->fields(['pass' => $marks['users_field_data.pass']])->condition('uid', 0, '<>')->execute();

FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'field_photo', 'type' => 'image'])->save();
FieldConfig::create(['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'field_photo', 'label' => 'Photo'])->save();
\Drupal::service('entity_display.repository')->getViewDisplay('node', 'article')->setComponent('field_photo', ['type' => 'image', 'settings' => ['image_style' => 'thumbnail', 'image_link' => 'file']])->save();

// A red photo, with its mark after the end of the image.
$image = imagecreatetruecolor(300, 200);
imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 0, 0));
imagepng($image, 'public://photo.png');
file_put_contents('public://photo.png', $marks['photo'], FILE_APPEND);
$photo = File::create(['uri' => 'public://photo.png', 'uid' => $user->id(), 'status' => 1]);
$photo->save();

$style = ImageStyle::load('thumbnail');
$style->createDerivative('public://photo.png', $style->buildUri('public://photo.png'));

$node = Node::create(['type' => 'article', 'title' => 'Test article', 'uid' => $user->id(), 'status' => 1, 'field_photo' => ['target_id' => $photo->id(), 'alt' => 'Test photo']]);
$node->save();

foreach ([(int) $user->id(), 0] as $uid) {
  Comment::create([
    'entity_type' => 'node',
    'entity_id' => $node->id(),
    'field_name' => 'comment',
    'comment_type' => 'comment',
    'uid' => $uid,
    'subject' => 'Test comment',
    'comment_body' => ['value' => 'Test comment text', 'format' => 'plain_text'],
    'name' => $marks['comment_field_data.name'],
    'mail' => $marks['comment_field_data.mail'] . '@example.com',
    'homepage' => 'https://example.com/' . $marks['comment_field_data.homepage'],
    'status' => 1,
  ])->save();
}

// Drupal creates these tables when something is saved in them.
\Drupal::flood()->register('test');
\Drupal::service('session_handler.storage')->write('test', 'test');

\Drupal::queue('sanitizer_test')->createItem('test');
\Drupal::service('batch.storage')->getId();
\Drupal::keyValueExpirable('sanitizer_test')->setWithExpire('test', 'test', 86400);
\Drupal::service('config.manager')->createSnapshot(\Drupal::service('config.storage'), \Drupal::service('config.storage.snapshot'));

// This fills the search index.
\Drupal::service('cron')->run();

// Drupal and cron need the real keys until here.
\Drupal::state()->setMultiple(['system.private_key' => $marks['key_value.value'], 'system.cron_key' => $marks['key_value.value']]);

// The update hook of the module becomes a pending update.
\Drupal::service('update.update_hook_registry')->setInstalledVersion('sanitizer_test', 11000);
