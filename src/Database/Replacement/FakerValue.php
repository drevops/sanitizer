<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

use Faker\Factory;
use Faker\Generator;
use Faker\Provider\Base;

/**
 * Writes a made-up value that looks real, from a formatter of Faker.
 */
class FakerValue implements ReplacementInterface {

  /**
   * Formatters that are refused, in lowercase.
   *
   * The first group copies, downloads or creates files. The second one calls a
   * PHP function that an argument names. The others are the methods of the
   * generator itself, and some of them can run any formatter.
   */
  protected const array REFUSED = [
    'file', 'filepath', 'image',
    'biasednumberbetween',
    'addprovider', 'ext', 'format', 'getformatter', 'getproviders', 'optional', 'parse', 'seed', 'unique', 'valid',
  ];

  /**
   * The generator that the formatters share.
   */
  protected static ?Generator $generator = NULL;

  /**
   * Runs the formatter.
   */
  protected \Closure $callback;

  /**
   * Create a replacement.
   *
   * @param string $formatter
   *   The name of the formatter.
   * @param list<mixed> $arguments
   *   The arguments of the formatter.
   *
   * @throws \InvalidArgumentException
   *   When the formatter doesn't exist, is refused, doesn't accept the
   *   arguments, or doesn't return a text or a number.
   */
  public function __construct(protected string $formatter, protected array $arguments = []) {
    // Faker also accepts "Class->method", which would get around the list.
    if (preg_match('/^[a-z]\w*$/iD', $formatter) !== 1 || in_array(strtolower($formatter), static::REFUSED, TRUE)) {
      throw new \InvalidArgumentException('is not a formatter that can be used');
    }

    $this->callback = static::findFormatter($formatter);

    try {
      $value = ($this->callback)(...$arguments);
    }
    catch (\Throwable $exception) {
      throw new \InvalidArgumentException('does not accept its arguments', 0, $exception);
    }

    // This formatter returns 1 of the items at random.
    $values = strtolower($formatter) === 'randomelement' && is_array($arguments[0] ?? NULL) ? $arguments[0] : [$value];

    if (!array_all($values, $this->isSupported(...))) {
      throw new \InvalidArgumentException('does not return a text or a number');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string|int|float {
    try {
      $result = ($this->callback)(...$this->arguments);
    }
    catch (\Throwable $exception) {
      throw new \UnexpectedValueException(sprintf('The Faker formatter "%s" failed.', $this->formatter), 0, $exception);
    }

    if (!$this->isSupported($result)) {
      throw new \UnexpectedValueException(sprintf('The Faker formatter "%s" did not return a text or a number.', $this->formatter));
    }

    return $result;
  }

  /**
   * Find the method of a formatter.
   *
   * The generator and all providers together use almost 2 MB of memory. The
   * formatters of the base provider are static, so they work without them.
   *
   * @throws \InvalidArgumentException
   *   When Faker doesn't have the formatter.
   */
  protected static function findFormatter(string $formatter): \Closure {
    if (method_exists(Base::class, $formatter)) {
      $method = new \ReflectionMethod(Base::class, $formatter);

      return $method->isPublic() ? $method->getClosure() : throw new \InvalidArgumentException('is unknown');
    }

    static::$generator ??= Factory::create('en_US');

    try {
      $callback = static::$generator->getFormatter($formatter);
    }
    catch (\InvalidArgumentException $exception) {
      throw new \InvalidArgumentException('is unknown', 0, $exception);
    }

    // The generator makes its protected methods callable too.
    if (!is_array($callback) || !(new \ReflectionMethod(...$callback))->isPublic()) {
      throw new \InvalidArgumentException('is unknown');
    }

    return $callback(...);
  }

  /**
   * Check if a result can be written to a column.
   *
   * @phpstan-assert-if-true string|int|float $value
   */
  protected function isSupported(mixed $value): bool {
    return is_string($value) || is_int($value) || is_float($value);
  }

}
