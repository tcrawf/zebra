<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Editor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Editor\EditedJson;

class EditedJsonTest extends TestCase
{
    private const array TYPES = [
        'name' => ['string', 'null'],
        'activity' => ['array'],
        'activity.key' => ['array'],
        'activity.key.id' => ['string', 'int'],
    ];

    public function testValidDataIsReturned(): void
    {
        $data = ['name' => null, 'activity' => ['key' => ['id' => 5]], 'other' => 1.5];

        $this->assertSame($data, EditedJson::decode((string) json_encode($data), self::TYPES));
        $this->assertSame([], EditedJson::decode('{}', self::TYPES));
    }

    #[DataProvider('invalidDataProvider')]
    public function testWrongTypeIsExplained(string $json, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);

        EditedJson::decode($json, self::TYPES);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidDataProvider(): array
    {
        return [
            'no object' => ['"text"', 'must be a JSON object'],
            'number instead of text' => ['{"name": 5}', '"name" must be text in quotes or null.'],
            'text instead of object' => ['{"activity": "svv"}', '"activity" must be an object or list.'],
            'nested value' => ['{"activity": {"key": {"id": []}}}', '"activity.key.id" must be text'],
        ];
    }
}
