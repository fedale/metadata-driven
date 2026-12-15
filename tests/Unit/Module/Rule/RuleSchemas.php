<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Rule;

use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\SchemaField;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;

/**
 * A field of every type and a variable of each kind, for the rule engine's tests.
 */
final class RuleSchemas
{
    public static function tickets(): RuleSchema
    {
        return new RuleSchema([
            new SchemaField('title', 'Title', ValueType::Text),
            new SchemaField('status', 'Status', ValueType::Choice, ['open' => 'Open', 'review' => 'In review', 'closed' => 'Closed']),
            new SchemaField('owner', 'Owner', ValueType::Id),
            new SchemaField('amount', 'Amount', ValueType::Number),
            new SchemaField('urgent', 'Urgent', ValueType::Boolean),
            new SchemaField('due', 'Due', ValueType::Date),
            new SchemaField('opened_at', 'Opened at', ValueType::DateTime),
            new SchemaField('slot', 'Slot', ValueType::Time),
            new SchemaField('tags', 'Tags', ValueType::List),
        ], [
            new VariableDefinition('CURRENT_USER', 'Current user', ValueType::Id),
            new VariableDefinition('CURRENT_USER.email', 'Current user\'s email', ValueType::Text),
            new VariableDefinition('CURRENT_USER.roles', 'Current user\'s roles', ValueType::List),
            new VariableDefinition('NOW', 'Now', ValueType::DateTime),
            new VariableDefinition('TODAY', 'Today', ValueType::Date),
            new VariableDefinition('LIMIT', 'Limit', ValueType::Number),
        ]);
    }
}
