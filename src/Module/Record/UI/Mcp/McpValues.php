<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

/**
 * How the writing tools take a record's values: as the REST API (docs/api.md, "Writing records").
 */
final class McpValues
{
    public const string FORMAT = 'Values as a record reads them (get_record): a text; a number, with decimals as a string ("12.50"); true or false; a date "2026-03-01", with a time in ISO 8601 with its offset; a time "08:15"; a select\'s or a status\'s option value, not its label; a list of strings for tags; the related record\'s id for a relation; the list of linked ids for a many-to-many; null empties a field. A file field takes only the ids of files the record already holds: files cannot be sent here.';
}
