<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\PresetLoader;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Files\Action;
use DrevOps\Sanitizer\Files\Decision;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\Rule;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the decisions of the files map.
 */
#[CoversClass(FilesMap::class)]
#[CoversClass(Decision::class)]
#[CoversClass(Rule::class)]
#[CoversClass(PresetLoader::class)]
#[Group('files')]
final class FilesMapTest extends IntegrationTestCase {

  /**
   * The files section of the example in section 5 of the specification.
   */
  protected const string SPEC_FILES = <<<'YAML'
    dummy:
      text: 'This is a dummy file.'
    map:
      'logo.svg': keep
      'icons/**': keep
      '**/*.pdf': dummy
      '**/*.html': {dummy: 'A dummy page.'}
      'forms/*.pdf': {file: dummies/form.pdf}
      '/invoice-\d+/i': dummy
      'tmp/**': exclude
    YAML;

  protected const string TEXT = 'This is a dummy file.';

  protected function setUp(): void {
    parent::setUp();

    File::dump(self::$sut . '/dummies/form.pdf', 'form');
    File::dump(self::$sut . '/dummies/photo.jpeg', 'photo');
    File::dump(self::$sut . '/dummies/LICENSE', 'license');
  }

  #[DataProvider('dataProviderDecide')]
  public function testDecide(string $files, string $path, Action $expected_action, ?string $expected_rule, ?string $expected_text = NULL, ?string $expected_file = NULL, array $excludes = [], string $preset = ''): void {
    $decision = $this->createMap($files, $excludes, $preset)->decide($path);

    $expected_file = $expected_file === NULL ? NULL : File::realpath(self::$sut) . '/' . $expected_file;
    $this->assertEquals(new Decision($expected_action, $expected_rule, $expected_text, $expected_file), $decision);
  }

  public static function dataProviderDecide(): \Iterator {
    // The table under "An example" in section 5 of the specification.
    yield 'spec: name' => [self::SPEC_FILES, 'logo.svg', Action::Keep, 'logo.svg'];
    yield 'spec: no line' => [self::SPEC_FILES, 'uploads/logo.svg', Action::Dummy, NULL, self::TEXT];
    yield 'spec: directory' => [self::SPEC_FILES, 'icons/social/x.svg', Action::Keep, 'icons/**'];
    yield 'spec: later line' => [self::SPEC_FILES, 'icons/guide.pdf', Action::Dummy, '**/*.pdf', self::TEXT];
    yield 'spec: own text' => [self::SPEC_FILES, 'pages/about.html', Action::Dummy, '**/*.html', 'A dummy page.'];
    yield 'spec: replacement file' => [self::SPEC_FILES, 'forms/leave.pdf', Action::File, 'forms/*.pdf', NULL, 'dummies/form.pdf'];
    yield 'spec: below the directory' => [self::SPEC_FILES, 'forms/2024/leave.pdf', Action::Dummy, '**/*.pdf', self::TEXT];
    yield 'spec: regular expression' => [self::SPEC_FILES, 'forms/Invoice-12.pdf', Action::Dummy, '/invoice-\d+/i', self::TEXT];
    yield 'spec: excluded' => [self::SPEC_FILES, 'tmp/import/users.csv', Action::Exclude, 'tmp/**'];

    $docs = "map: {'docs/**': keep, 'docs/**/*.pdf': dummy}";
    yield 'spec: case' => [$docs, 'docs/SCAN.PDF', Action::Dummy, 'docs/**/*.pdf'];
    yield 'spec: case, other file' => [$docs, 'docs/scan.txt', Action::Keep, 'docs/**'];

    $private = "map: {'**': keep, 'private/**': dummy, 'private/logo.svg': keep}";
    yield 'spec: general line' => [$private, 'a.txt', Action::Keep, '**'];
    yield 'spec: exception' => [$private, 'private/a.txt', Action::Dummy, 'private/**'];
    yield 'spec: exception of an exception' => [$private, 'private/logo.svg', Action::Keep, 'private/logo.svg'];

    $excludes = ['private/**', '**/*.zip'];
    yield 'spec: option wins over keep' => [$private, 'private/logo.svg', Action::Exclude, '--exclude=private/**', NULL, NULL, $excludes];
    yield 'spec: second path of the option' => [$private, '2024/a.zip', Action::Exclude, '--exclude=**/*.zip', NULL, NULL, $excludes];
    yield 'spec: not in the option' => [$private, 'a.txt', Action::Keep, '**', NULL, NULL, $excludes];

    $forms = "map: {'forms/**': {file: dummies/form.pdf}}";
    yield 'spec: type of the replacement file' => [$forms, 'forms/leave.pdf', Action::File, 'forms/**', NULL, 'dummies/form.pdf'];
    yield 'spec: other type' => [$forms, 'forms/leave.docx', Action::Dummy, 'forms/**'];
    yield 'spec: case of the type' => [$forms, 'forms/LEAVE.PDF', Action::File, 'forms/**', NULL, 'dummies/form.pdf'];
    yield 'spec: jpeg is jpg' => ["map: {'*.jpg': {file: dummies/photo.jpeg}}", 'a.jpg', Action::File, '*.jpg', NULL, 'dummies/photo.jpeg'];
    yield 'other type, with a text' => ["{dummy: {text: Text}, map: {'forms/**': {file: dummies/form.pdf}}}", 'forms/leave.docx', Action::Dummy, 'forms/**', 'Text'];
    yield 'replacement file without an extension' => ["map: {'**': {file: dummies/LICENSE}}", 'a/README', Action::File, '**', NULL, 'dummies/LICENSE'];

    yield 'empty map' => ['map: {}', 'a.txt', Action::Dummy, NULL];
    yield 'name that is a number' => ['map: {123: keep}', '123', Action::Keep, '123'];

    // PHP can't compare the expression with a path that isn't valid UTF-8.
    $failure = "{dummy: {text: Text}, map: {'/^a/u': exclude, '**': keep}}";
    yield 'spec: failed expression' => [$failure, "\xFF.txt", Action::Dummy, '/^a/u', 'Text'];
    yield 'failed expression, option' => [$failure, "\xFF.txt", Action::Exclude, '--exclude=**', NULL, NULL, ['**']];
    yield 'failed expression, other file' => [$failure, 'é.txt', Action::Keep, '**'];

    // The lines in section 8 of the specification.
    yield 'preset: css' => ['map: {}', 'css/css_1.css', Action::Exclude, 'css/css_*', NULL, NULL, [], 'drupal'];
    yield 'preset: js' => ['map: {}', 'js/js_1.js', Action::Exclude, 'js/js_*', NULL, NULL, [], 'drupal'];
    yield 'preset: php' => ['map: {}', 'php/twig/a/b.php', Action::Exclude, 'php/**', NULL, NULL, [], 'drupal'];
    yield 'preset: htaccess' => ['map: {}', '.htaccess', Action::Keep, '**/.htaccess', NULL, NULL, [], 'drupal'];
    yield 'preset: htaccess in a directory' => ['map: {}', 'private/.htaccess', Action::Keep, '**/.htaccess', NULL, NULL, [], 'drupal'];
    yield 'preset: image style' => ['map: {}', 'styles/large/public/a.png', Action::Dummy, NULL, NULL, NULL, [], 'drupal'];
    yield 'preset: line of the profile' => ["map: {'styles/**': exclude}", 'styles/large/public/a.png', Action::Exclude, 'styles/**', NULL, NULL, [], 'drupal'];
    yield 'preset: line of the profile wins' => ["map: {'**': dummy}", '.htaccess', Action::Dummy, '**', NULL, NULL, [], 'drupal'];
    yield 'preset: replaced line' => ["map: {'**/.htaccess': exclude}", '.htaccess', Action::Exclude, '**/.htaccess', NULL, NULL, [], 'drupal'];
    yield 'preset: replaced line has its own position' => ["map: {'**': dummy, '**/.htaccess': exclude}", '.htaccess', Action::Exclude, '**/.htaccess', NULL, NULL, [], 'drupal'];
  }

  public function testAbsoluteReplacementFile(): void {
    $file = File::realpath(self::$sut) . '/dummies/form.pdf';

    $this->assertSame($file, $this->createMap(sprintf("map: {'*.pdf': {file: '%s'}}", $file))->decide('a.pdf')->file);
  }

  #[DataProvider('dataProviderCreateError')]
  public function testCreateError(string $line, string $expected_message, array $excludes = []): void {
    File::mkdir(self::$sut . '/directory.pdf');

    try {
      $this->createMap(sprintf("map: {'**': keep, %s}", $line), $excludes);
      $this->fail('An exception was expected.');
    }
    catch (ConfigException $exception) {
      $this->assertStringContainsString($expected_message, $exception->getMessage());
      $this->assertStringNotContainsString('S3cret', $exception->getMessage());
    }
  }

  public static function dataProviderCreateError(): \Iterator {
    $action = 'The line "a.pdf" in the files map is wrong: its action is unknown. Known actions: keep, dummy, exclude,';
    yield 'unknown action' => ['a.pdf: S3cret', $action];
    yield 'action in uppercase' => ['a.pdf: KEEP', $action];
    yield 'no action' => ['a.pdf: ', $action];
    yield 'true' => ['a.pdf: true', $action];
    yield 'list' => ['a.pdf: [keep]', $action];
    yield 'empty map' => ['a.pdf: {}', $action];
    yield 'unknown key' => ['a.pdf: {text: S3cret}', $action];
    yield '2 keys' => ['a.pdf: {dummy: S3cret, file: dummies/form.pdf}', $action];

    $text = 'The line "a.pdf" in the files map is wrong: the text of "dummy" is empty or is not a text value.';
    yield 'empty text' => ["a.pdf: {dummy: ''}", $text];
    yield 'text without a value' => ['a.pdf: {dummy: }', $text];
    yield 'text that is a number' => ['a.pdf: {dummy: 1}', $text];

    $file = 'The line "a.pdf" in the files map is wrong: its replacement file does not exist or cannot be read.';
    yield 'missing replacement file' => ['a.pdf: {file: dummies/S3cret.pdf}', $file];
    yield 'directory as a replacement file' => ['a.pdf: {file: directory.pdf}', $file];
    yield 'empty path' => ["a.pdf: {file: ''}", 'the path of "file" is empty or is not a text value.'];
    yield 'path without a value' => ['a.pdf: {file: }', 'the path of "file" is empty or is not a text value.'];

    yield 'spec: type that never matches' => ["'forms/*.docx': {file: dummies/form.pdf}", 'The line "forms/*.docx" in the files map is wrong: it matches no file of the same type as its replacement file'];
    yield 'invalid expression' => ["'/(a/': keep", 'The path pattern "/(a/" is wrong: it is not a valid regular expression.'];
    yield 'wrong wildcard' => ["'icons/**.svg': keep", 'The path pattern "icons/**.svg" is wrong'];
    yield 'expression in the option' => ['a.pdf: keep', 'The path pattern "/^a/" is wrong: a path cannot start with "/"', ['/^a/']];
  }

  /**
   * Create the map of a profile.
   *
   * @param string $files
   *   The files section of the profile, as YAML.
   * @param array $excludes
   *   The paths to leave out.
   * @param string $preset
   *   The preset of the profile. Empty for a profile without one.
   */
  protected function createMap(string $files, array $excludes = [], string $preset = ''): FilesMap {
    $config = sprintf("profiles:\n  site:\n%s    files:\n%s\n", $preset === '' ? '' : sprintf("    preset: %s\n", $preset), preg_replace('/^/m', '      ', $files));
    File::dump(self::$sut . '/sanitizer.yml', $config);

    return FilesMap::create((new ProfileLoader())->load(self::$sut . '/sanitizer.yml', 'site'), array_values(array_filter($excludes, is_string(...))));
  }

}
