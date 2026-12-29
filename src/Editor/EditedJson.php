<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Editor;

/**
 * Reads JSON that the user edited, and explains values of the wrong type.
 */
final class EditedJson
{
    private const array TYPE_NAMES = [
        'string' => 'text in quotes',
        'int' => 'a number',
        'bool' => 'true or false',
        'array' => 'an object or list',
        'null' => 'null',
    ];

    /**
     * Decode a JSON object and check the types of its values. Missing values are not reported.
     *
     * @param string $json
     * @param array<string, list<string>> $types Allowed types by path, e.g. ['activity.key.id' => ['string', 'int']]
     * @return array<string, mixed>
     * @throws \JsonException If the JSON is invalid
     * @throws \UnexpectedValueException If a value has the wrong type
     */
    public static function decode(string $json, array $types): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \UnexpectedValueException('The content must be a JSON object.');
        }

        foreach ($types as $path => $allowedTypes) {
            $value = $data;
            foreach (explode('.', $path) as $key) {
                if (!is_array($value) || !array_key_exists($key, $value)) {
                    continue 2;
                }
                $value = $value[$key];
            }

            if (!in_array(get_debug_type($value), $allowedTypes, true)) {
                $names = array_map(static fn(string $type): string => self::TYPE_NAMES[$type], $allowedTypes);
                throw new \UnexpectedValueException(sprintf('"%s" must be %s.', $path, implode(' or ', $names)));
            }
        }

        return $data;
    }
}
