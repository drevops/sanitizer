<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Writes random letters and digits, as many as the value has characters.
 */
class RandomizeText implements ReplacementInterface {

  /**
   * The characters of a random text.
   */
  protected const string CHARACTERS = '0123456789abcdefghijklmnopqrstuvwxyz';

  /**
   * The number of characters that a shorter value gets.
   */
  protected const int MIN_LENGTH = 3;

  /**
   * Gives the random characters.
   */
  protected Randomizer $randomizer;

  /**
   * Create a replacement.
   *
   * @param int $maxLength
   *   The number of characters that the column has room for.
   * @param bool $isBinary
   *   Whether the values are bytes and not UTF-8 text.
   */
  public function __construct(protected int $maxLength = PHP_INT_MAX, protected bool $isBinary = FALSE) {
    // The random characters don't depend on the real value, so a fast generator
    // reveals nothing about it.
    $this->randomizer = new Randomizer(new Xoshiro256StarStar());
  }

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string {
    if ($value === '') {
      return '';
    }

    // Both values of a boolean get a text of the same length.
    return $this->createText(is_bool($value) ? 'false' : (string) $value, $this->maxLength);
  }

  /**
   * Create a random text.
   *
   * @param string $value
   *   The value that the text has the length of.
   * @param int $max_length
   *   The highest number of characters.
   */
  protected function createText(string $value, int $max_length): string {
    $length = $this->isBinary ? strlen($value) : mb_strlen($value, 'UTF-8');

    return $this->randomizer->getBytesFromString(self::CHARACTERS, max(min(max($length, static::MIN_LENGTH), $max_length), 1));
  }

}
