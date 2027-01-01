<?php

namespace SuperAdmin\Admin\Hisab;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** Extra fields that a company adds to its entries and parties. */
final class CustomFields
{
    public const TYPES = ['TEXT' => 'Text', 'NUMBER' => 'Number', 'DATE' => 'Date', 'SELECT' => 'Choice', 'CHECKBOX' => 'Yes or no'];

    public function __construct(private Books $books) {}

    /** The active fields of ENTRY or PARTY. */
    public function of(string $entity): Collection
    {
        return $this->books->table('custom_field')->where('entity', $entity)->where('is_active', true)->orderBy('sort')->orderBy('id')->get();
    }

    /** @return list<string> */
    public static function choices(object $field): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) $field->options)), fn ($o) => $o !== ''));
    }

    /** Checks what a form sent and returns it as JSON. */
    public function clean(string $entity, array $input): ?string
    {
        $values = [];
        foreach ($this->of($entity) as $field) {
            $value = $input[$field->code] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value === '') {
                if ($field->is_required) {
                    throw new InvalidArgumentException(__('Fill in ":field".', ['field' => $field->label]));
                }

                continue;
            }
            $ok = match ($field->type) {
                'NUMBER' => is_numeric($value),
                'DATE' => Carbon::hasFormat($value, 'Y-m-d'),
                'SELECT' => in_array($value, self::choices($field), true),
                'CHECKBOX' => $value === '1',
                default => mb_strlen($value) <= 500,
            };
            if (! $ok) {
                throw new InvalidArgumentException(__('":field" is not right.', ['field' => $field->label]));
            }
            $values[$field->code] = $value;
        }

        return $values === [] ? null : json_encode($values, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, string> label => value, for showing */
    public function show(string $entity, ?string $json): array
    {
        $values = $json === null ? [] : json_decode($json, true);
        $shown = [];
        foreach ($this->of($entity) as $field) {
            if (isset($values[$field->code])) {
                $shown[$field->label] = $field->type === 'CHECKBOX' ? __('Yes') : $values[$field->code];
            }
        }

        return $shown;
    }
}
