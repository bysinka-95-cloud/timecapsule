<?php

use Aws\Command;
use Aws\MockHandler;
use Aws\Rekognition\Exception\RekognitionException;
use Aws\Rekognition\RekognitionClient;
use Aws\Result;
use PHPUnit\Framework\TestCase;

final class ModerationTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('MODERATION'); // unset
    }

    private static function client(MockHandler $mock): RekognitionClient
    {
        return new RekognitionClient([
            'region' => 'eu-central-1',
            'credentials' => false,
            'handler' => $mock,
        ]);
    }

    public function testBlockedLabelsMatchParentCategory(): void
    {
        $labels = [
            ['Name' => 'Weapons', 'ParentName' => 'Violence', 'Confidence' => 97.0, 'TaxonomyLevel' => 2],
            ['Name' => 'Violence', 'ParentName' => '', 'Confidence' => 97.0, 'TaxonomyLevel' => 1],
        ];
        $this->assertSame(['Violence'], moderation_blocked_labels($labels));
    }

    public function testAllowedCategoriesAreNotBlocked(): void
    {
        $labels = [
            ['Name' => 'Alcoholic Beverages', 'ParentName' => 'Alcohol', 'Confidence' => 92.0, 'TaxonomyLevel' => 2],
            ['Name' => 'Alcohol', 'ParentName' => '', 'Confidence' => 92.0, 'TaxonomyLevel' => 1],
        ];
        $this->assertSame([], moderation_blocked_labels($labels));
    }

    public function testDetectReturnsBlockedLabels(): void
    {
        $mock = new MockHandler([new Result(['ModerationLabels' => [
            ['Name' => 'Smoking', 'ParentName' => 'Drugs & Tobacco Paraphernalia & Use', 'Confidence' => 88.0, 'TaxonomyLevel' => 3],
            ['Name' => 'Drugs & Tobacco', 'ParentName' => '', 'Confidence' => 88.0, 'TaxonomyLevel' => 1],
        ]])]);

        $this->assertSame(['Drugs & Tobacco'], moderation_detect(self::client($mock), 'image-bytes'));
        $this->assertSame(60.0, $mock->getLastCommand()['MinConfidence']);
        $this->assertSame('image-bytes', $mock->getLastCommand()['Image']['Bytes']);
    }

    public function testDetectReturnsNullOnAccessDenied(): void
    {
        $mock = new MockHandler([new RekognitionException(
            'not authorized',
            new Command('DetectModerationLabels'),
            ['code' => 'AccessDeniedException']
        )]);

        $log = ini_set('error_log', '/dev/null'); // keep test output clean
        try {
            $this->assertNull(moderation_detect(self::client($mock), 'image-bytes'));
        } finally {
            ini_set('error_log', $log);
        }
    }

    public function testModerateUploadSkippedWhenDisabled(): void
    {
        $this->assertSame([], moderate_upload(['file' => ['tmp_name' => '/nonexistent'], 'mime' => 'image/jpeg']));
    }

    public function testModerateUploadRejectsGifWithoutCall(): void
    {
        putenv('MODERATION=rekognition');
        // No client is created for a GIF, so no AWS call and no credentials are needed.
        $this->assertNull(moderate_upload(['file' => ['tmp_name' => '/nonexistent'], 'mime' => 'image/gif']));
    }
}
