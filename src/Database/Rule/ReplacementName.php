<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

/**
 * The replacements that a rule can name.
 */
enum ReplacementName: string {

  case Keep = 'keep';
  case SetNull = 'setNull';
  case SetValue = 'setValue';
  case Template = 'template';
  case RandomizeText = 'randomizeText';
  case RandomizeNumber = 'randomizeNumber';
  case RandomizeEmail = 'randomizeEmail';
  case Faker = 'faker';
  case JsonData = 'jsonData';
  case SerializedData = 'serializedData';

  /**
   * Get the parameters of the replacement.
   *
   * @return array<string, bool>
   *   Whether the parameter is required, keyed by its name.
   */
  public function getParameters(): array {
    return match ($this) {
      self::SetValue => ['value' => TRUE],
      self::Template => ['text' => TRUE],
      self::Faker => ['formatter' => TRUE, 'arguments' => FALSE],
      self::JsonData, self::SerializedData => ['values' => TRUE],
      default => [],
    };
  }

  /**
   * Check if the replacement changes the values inside a structure.
   */
  public function isStructured(): bool {
    return $this === self::JsonData || $this === self::SerializedData;
  }

}
