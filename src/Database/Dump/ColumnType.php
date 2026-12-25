<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * How the values of a column are written as SQL.
 */
enum ColumnType {

  case Binary;
  case Number;
  case Text;

  /**
   * Types with values that are bytes and not characters.
   *
   * MySQL has "geomcollection" for what MariaDB has "geometrycollection".
   */
  protected const array BINARY = [
    'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'vector',
    'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geomcollection', 'geometrycollection',
  ];

  /**
   * Types with values that are numbers. The driver reads "bit" as a number.
   */
  protected const array NUMBER = [
    'bit', 'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double',
  ];

  /**
   * Get the type for a data type of the server, such as "varchar".
   */
  public static function fromDataType(string $data_type): self {
    $data_type = strtolower($data_type);

    return match (TRUE) {
      in_array($data_type, self::BINARY, TRUE) => self::Binary,
      in_array($data_type, self::NUMBER, TRUE) => self::Number,
      default => self::Text,
    };
  }

}
