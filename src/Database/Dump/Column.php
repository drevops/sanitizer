<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * A column of a table.
 */
readonly class Column {

  /**
   * How the values are written as SQL.
   */
  public ColumnType $type;

  /**
   * Create a column.
   *
   * @param string $name
   *   The name.
   * @param string $dataType
   *   The data type of the server, such as "varchar".
   * @param string $definition
   *   The complete type, such as "int(10) unsigned" or "enum('a','b')".
   * @param bool $isNullable
   *   Whether the column can be NULL.
   * @param bool $isGenerated
   *   Whether the server fills the column from other ones.
   * @param int|null $maxLength
   *   The highest number of characters of a text, or of bytes for a binary
   *   column and for the "TEXT" types. NULL for the other types.
   * @param string|null $collation
   *   The collation of a text, "ENUM" or "SET" column. NULL for the other
   *   types.
   */
  public function __construct(
    public string $name,
    public string $dataType,
    public string $definition = '',
    public bool $isNullable = TRUE,
    public bool $isGenerated = FALSE,
    public ?int $maxLength = NULL,
    public ?string $collation = NULL,
  ) {
    $this->type = ColumnType::fromDataType($dataType);
  }

  /**
   * Check if 2 names stand for the same column of a table.
   *
   * The server ignores the case of column names on every system.
   */
  public static function isSameName(string $name, string $other): bool {
    return mb_strtolower($name, 'UTF-8') === mb_strtolower($other, 'UTF-8');
  }

  /**
   * Check if the column has text of any form.
   */
  public function isText(): bool {
    return in_array($this->dataType, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], TRUE);
  }

  /**
   * Check if the server compares the text with the case of its letters.
   */
  public function isCaseSensitive(): bool {
    return preg_match('/(^|_)(binary|bin|cs)(_|$)/', (string) $this->collation) === 1;
  }

  /**
   * Check if the length of the text is limited in characters and not in bytes.
   */
  public function isCharacterLimited(): bool {
    return in_array($this->dataType, ['char', 'varchar'], TRUE);
  }

  /**
   * Check if the column has bytes of any form.
   */
  public function isBytes(): bool {
    return in_array($this->dataType, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'], TRUE);
  }

  /**
   * Check if the column has a binary format that only the server can write.
   */
  public function isSpecialBinary(): bool {
    return $this->type === ColumnType::Binary && !$this->isBytes();
  }

}
