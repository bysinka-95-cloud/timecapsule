<?php

use PHPUnit\Framework\TestCase;

final class HelpersTest extends TestCase
{
    public function testEscapesHtml(): void
    {
        $this->assertSame('&lt;b class=&quot;x&quot;&gt;it&#039;s&lt;/b&gt;', e('<b class="x">it\'s</b>'));
        $this->assertSame('', e(null));
    }

    public function testExcerptCutsLongTextByCharacters(): void
    {
        $this->assertSame('short', excerpt('short'));
        $this->assertSame(str_repeat('я', 120) . '…', excerpt(str_repeat('я', 200)));
    }

    public function testAuthorNameIsEmailBeforeAt(): void
    {
        $this->assertSame('anna', author_name('anna@example.com'));
    }

    public function testFormatUtcConvertsToUtc(): void
    {
        $this->assertSame('1 Jan 2027, 10:00 UTC', format_utc('2027-01-01 10:00:00'));
        $chisinau = new DateTimeImmutable('2027-01-01 12:00', new DateTimeZone('Europe/Chisinau'));
        $this->assertSame('1 Jan 2027, 10:00 UTC', format_utc($chisinau));
    }

    public function testCountdown(): void
    {
        $this->assertSame('Opening soon…', countdown(new DateTimeImmutable('-1 minute')));
        $this->assertSame('Opens in 2 minutes', countdown(new DateTimeImmutable('+90 seconds')));
        $this->assertSame('Opens in 1 hour', countdown(new DateTimeImmutable('+1 hour +1 minute')));
        $this->assertSame('Opens in 3 days', countdown(new DateTimeImmutable('+3 days +1 minute')));
    }

    public function testConfigReadsEnvironmentWithDefaults(): void
    {
        putenv('TEST_INT=7');
        putenv('TEST_BOOL=true');
        $this->assertSame(7, config_int('TEST_INT', 5));
        $this->assertTrue(config_bool('TEST_BOOL'));

        putenv('TEST_INT=abc');
        putenv('TEST_BOOL=');
        $this->assertSame(5, config_int('TEST_INT', 5));
        $this->assertTrue(config_bool('TEST_BOOL', true));

        putenv('TEST_INT');
        putenv('TEST_BOOL');
    }

    public function testFieldHelpersMarkInvalidFields(): void
    {
        $errors = ['email' => 'Enter a valid email address.'];

        $this->assertSame('field has-error', field_class($errors, 'email'));
        $this->assertSame('field', field_class($errors, 'title'));
        $this->assertSame(
            ' aria-invalid="true" aria-describedby="email-hint email-error"',
            field_aria($errors, 'email', true)
        );
        $this->assertSame('', field_error($errors, 'title'));
    }
}
