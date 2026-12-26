<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Database\Dump\TableMode;
use DrevOps\Sanitizer\Database\Rule\ReplacementName;
use DrevOps\Sanitizer\Database\Rule\Rule;
use DrevOps\Sanitizer\Database\Rule\TableEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for loading a profile from a file.
 */
#[CoversClass(ProfileLoader::class)]
#[CoversClass(Profile::class)]
final class ProfileLoaderTest extends IntegrationTestCase {

  protected const string CONFIG = <<<'YAML'
    sanitizer:
      profile: site
    profiles:
      site:
        preset: drupal
        db:
          tables:
            customer: {columns: {email: randomizeEmail}}
            legacy_*: structure
        files:
          dummy: {text: 'A dummy.'}
          map:
            'logo.svg': keep
            'forms/*.pdf': {file: dummies/form.pdf}
      migration:
        db:
          tables:
            members: structure
      2024:
        files:
          map: {}
      empty: {}
    YAML;

  public function testLoad(): void {
    $profile = (new ProfileLoader())->load($this->createConfig(self::CONFIG));

    $this->assertSame('site', $profile->name);
    $this->assertSame(File::realpath(self::$sut), $profile->directory);
    $this->assertSame('drupal', $profile->preset);
    $this->assertEquals([new TableEntry('customer', columns: ['email' => [new Rule(ReplacementName::RandomizeEmail)]]), new TableEntry('legacy_*', TableMode::Structure)], $profile->getTables());
    $this->assertSame(['logo.svg' => 'keep', 'forms/*.pdf' => ['file' => 'dummies/form.pdf']], $profile->getFilesMap());
    $this->assertSame('A dummy.', $profile->dummyText);
  }

  public function testLoadKeepsProfilesApart(): void {
    $file = $this->createConfig(self::CONFIG);
    $loader = new ProfileLoader();
    $loader->load($file, 'site');

    $profile = $loader->load($file, 'migration');

    $this->assertEquals(new Profile('migration', File::realpath(self::$sut), NULL, [new TableEntry('members', TableMode::Structure)]), $profile);
  }

  public function testLoadNumericName(): void {
    $profile = (new ProfileLoader())->load($this->createConfig(self::CONFIG), '2024');

    $this->assertSame('2024', $profile->name);
    $this->assertSame([], $profile->getFilesMap());
    $this->assertNull($profile->dummyText);
  }

  public function testMissingSections(): void {
    $profile = (new ProfileLoader())->load($this->createConfig(self::CONFIG), 'empty');

    foreach (['db' => $profile->getTables(...), 'files' => $profile->getFilesMap(...)] as $section => $callback) {
      try {
        $callback();
        $this->fail('An exception was expected.');
      }
      catch (ConfigException $exception) {
        $this->assertSame(sprintf('The profile "empty" has no "%s" section, which this command needs.', $section), $exception->getMessage());
      }
    }
  }

  public function testEmptyRules(): void {
    $this->assertSame([], (new ProfileLoader())->load($this->createConfig('profiles: {site: {db: {}}}'), 'site')->getTables());
  }

  #[DataProvider('dataProviderLoadError')]
  public function testLoadError(string $content, ?string $name, string $expected_message): void {
    $file = $this->createConfig($content);

    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_message);

    (new ProfileLoader())->load($file, $name);
  }

  public static function dataProviderLoadError(): \Iterator {
    yield 'empty file' => ['', NULL, 'is empty or is not a map.'];
    yield 'text' => ['text', NULL, 'is empty or is not a map.'];
    yield 'list' => ['- site', NULL, 'is empty or is not a map.'];
    yield 'invalid YAML' => ["profiles:\n  site: [", NULL, 'is not valid YAML: see line 2.'];
    yield 'unknown profile' => [self::CONFIG, 'other', 'The profile "other" is not in the configuration file. Profiles in the file: site, migration, 2024, empty.'];
    yield 'empty profile name' => [self::CONFIG, '', 'The profile "" is not in the configuration file.'];
    yield 'unknown default profile' => ['sanitizer: {profile: other}', NULL, 'The profile "other" is not in the configuration file. Profiles in the file: none.'];
    yield 'no profile chosen' => ['profiles: {site: {}}', NULL, 'No profile is chosen.'];
    yield 'unknown preset' => ['profiles: {site: {preset: joomla}}', 'site', 'The preset "joomla" in "profiles.site.preset" is unknown. Known presets: drupal.'];
    yield 'preset without a value' => ['profiles: {site: {preset: }}', 'site', '"profiles.site.preset" must be a text value.'];
    yield 'default profile that is not text' => ['sanitizer: {profile: [site]}', 'site', '"sanitizer.profile" must be a text value.'];
    yield 'unknown top-level key' => ["profiles: {site: {}}\nprofile: site", 'site', 'Unknown key "profile" at the top level of the configuration file. Known keys: sanitizer, profiles.'];
    yield 'unknown app setting' => ['sanitizer: {profiles: site}', 'site', 'Unknown key "profiles" in "sanitizer".'];
    yield 'unknown profile key' => ['profiles: {site: {database: {}}}', 'site', 'Unknown key "database" in "profiles.site". Known keys: preset, db, files.'];
    yield 'unknown db key' => ['profiles: {site: {db: {table: {}}}}', 'site', 'Unknown key "table" in "profiles.site.db". Known keys: tables.'];
    yield 'unknown files key' => ['profiles: {site: {files: {maps: {}}}}', 'site', 'Unknown key "maps" in "profiles.site.files". Known keys: map, dummy.'];
    yield 'unknown key in another profile' => ['profiles: {site: {}, other: {dbs: {}}}', 'site', 'Unknown key "dbs" in "profiles.other".'];
    yield 'profiles as a list' => ['profiles: [site]', 'site', '"profiles" must be a map.'];
    yield 'profile without a value' => ['profiles: {site: }', 'site', '"profiles.site" must be a map.'];
    yield 'db without a value' => ['profiles: {site: {db: }}', 'site', '"profiles.site.db" must be a map.'];
    yield 'rules of gdpr-dump' => ['profiles: {site: {db: {gdpr_dump: {}}}}', 'site', '"gdpr_dump" is a key of gdpr-dump. Write the rules under "tables".'];
    yield 'tables without a value' => ['profiles: {site: {db: {tables: }}}', 'site', '"profiles.site.db.tables" must be a map. For an empty map, use {}.'];
    yield 'wrong rule in another profile' => ['profiles: {site: {}, other: {db: {tables: {a: other}}}}', 'site', '"profiles.other.db.tables.a" must be 1 of the words'];
    yield 'files without rules' => ['profiles: {site: {files: {}}}', 'site', '"profiles.site.files" has no "map" key.'];
    yield 'files dummy without a value' => ['profiles: {site: {files: {map: {}, dummy: }}}', 'site', '"profiles.site.files.dummy" must be a map.'];
    yield 'unknown files dummy key' => ['profiles: {site: {files: {map: {}, dummy: {txt: a}}}}', 'site', 'Unknown key "txt" in "profiles.site.files.dummy". Known keys: text.'];
    yield 'empty files dummy text' => ['profiles: {site: {files: {map: {}, dummy: {text: ""}}}}', 'site', '"profiles.site.files.dummy.text" must be a text value.'];
    yield 'files map as a list' => ['profiles: {site: {files: {map: [a]}}}', 'site', '"profiles.site.files.map" must be a map.'];
  }

  #[DataProvider('dataProviderLoadFileError')]
  public function testLoadFileError(string $file, string $expected_message): void {
    File::mkdir(self::$sut . '/directory');

    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_message);

    (new ProfileLoader())->load($file === '' ? '' : self::$sut . '/' . $file);
  }

  public static function dataProviderLoadFileError(): \Iterator {
    yield 'empty path' => ['', 'The path to the configuration file is empty.'];
    yield 'missing file' => ['missing.yml', 'missing.yml" does not exist.'];
    yield 'directory' => ['directory', 'directory" cannot be read.'];
  }

  #[DataProvider('dataProviderInvalidYamlHidesContent')]
  public function testInvalidYamlHidesContent(string $line): void {
    $file = $this->createConfig("profiles:\n" . $line);

    try {
      (new ProfileLoader())->load($file);
      $this->fail('An exception was expected.');
    }
    catch (ConfigException $exception) {
      $this->assertStringContainsString('is not valid YAML', $exception->getMessage());
      $this->assertStringNotContainsString('S3cret', (string) $exception);
    }
  }

  public static function dataProviderInvalidYamlHidesContent(): \Iterator {
    yield 'unclosed quote' => ['  password: "S3cret'];
    yield 'unclosed map' => ['  database: {password: S3cret'];
    yield 'wrong indentation' => ["  user: a\n   password: S3cret"];
  }

  /**
   * Create a configuration file.
   */
  protected function createConfig(string $content): string {
    $file = self::$sut . '/sanitizer.yml';
    File::dump($file, $content);

    return $file;
  }

}
