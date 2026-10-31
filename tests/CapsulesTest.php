<?php

use PHPUnit\Framework\TestCase;

final class CapsulesTest extends TestCase
{
    private const OWNER = ['id' => 1];
    private const STRANGER = ['id' => 2];

    public function testParseOpenAtPrefersUtcValueAndDropsSeconds(): void
    {
        $moment = parse_open_at('2027-01-01T09:30:45.123Z', '2027-01-01T10:30');
        $this->assertSame('2027-01-01 09:30:00', $moment->format('Y-m-d H:i:s'));
    }

    public function testParseOpenAtFallsBackToLocalValue(): void
    {
        $moment = parse_open_at('', '2027-01-01T10:30');
        $this->assertSame('2027-01-01 10:30:00', $moment->format('Y-m-d H:i:s'));
    }

    public function testParseOpenAtRejectsInvalidDates(): void
    {
        $this->assertNull(parse_open_at('', '2026-02-31T10:00'));
        $this->assertNull(parse_open_at('', '2027-01-01T25:00'));
        $this->assertNull(parse_open_at('', 'tomorrow'));
    }

    public function testOwnerAlwaysSeesCapsule(): void
    {
        $sealed = $this->capsule(isPublic: false, openedAt: null);
        $this->assertTrue(capsule_can_view($sealed, self::OWNER));
    }

    public function testOthersSeeOnlyOpenedPublicCapsules(): void
    {
        $this->assertTrue(capsule_can_view($this->capsule(true, '2026-01-01 00:00:00'), self::STRANGER));
        $this->assertTrue(capsule_can_view($this->capsule(true, '2026-01-01 00:00:00'), null));
        $this->assertFalse(capsule_can_view($this->capsule(true, null), self::STRANGER));
        $this->assertFalse(capsule_can_view($this->capsule(false, '2026-01-01 00:00:00'), self::STRANGER));
    }

    public function testValidateAcceptsCorrectForm(): void
    {
        [$data, $errors, $upload] = capsule_validate([
            'title' => '  To me in 2030  ',
            'message' => 'Hello from the past',
            'open_at_utc' => '2030-01-01T00:00:00.000Z',
            'recipient_email' => 'anna@example.com',
            'is_public' => '1',
        ], null);

        $this->assertSame([], $errors);
        $this->assertSame('To me in 2030', $data['title']);
        $this->assertTrue($data['is_public']);
        $this->assertNull($upload);
    }

    public function testValidateReportsEveryBadField(): void
    {
        [, $errors] = capsule_validate([
            'title' => str_repeat('a', 121),
            'message' => '',
            'open_at_utc' => '2000-01-01T00:00:00Z',
            'recipient_email' => 'not-an-email',
        ], null);

        $this->assertSame([
            'title' => 'Title must be at most 120 characters.',
            'message' => 'Write a message.',
            'open_at' => 'The open time must be in the future.',
            'recipient_email' => 'Enter a valid email address.',
        ], $errors);
    }

    private function capsule(bool $isPublic, ?string $openedAt): array
    {
        return ['user_id' => 1, 'is_public' => $isPublic, 'opened_at' => $openedAt];
    }
}
