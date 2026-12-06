<?php
// Image moderation for the public wall.
//
// Before a picture goes to the public wall, Amazon Rekognition (DetectModerationLabels)
// looks at its bytes and returns moderation labels. The app blocks the categories in
// MODERATION_BLOCKED. The rest of the app only uses moderate_upload().
//
// MODERATION=rekognition in .env turns the check on. Without it (local / Docker) nothing is
// checked. There are no access keys here: the AWS SDK takes temporary credentials from the
// IAM role of the EC2 instance (policy timecapsule-dev-app-rekognition).

use Aws\Exception\AwsException;
use Aws\Rekognition\RekognitionClient;

// Top-level (L1) categories of the Rekognition moderation taxonomy that may not be on the wall.
// Allowed: "Swimwear or Underwear", "Alcohol", "Rude Gestures", "Gambling".
const MODERATION_BLOCKED = [
    'Explicit',
    'Non-Explicit Nudity of Intimate parts and Kissing',
    'Violence',
    'Visually Disturbing',
    'Drugs & Tobacco',
    'Hate Symbols',
];

// Rekognition returns only labels with at least this confidence (its default is 50).
const MODERATION_MIN_CONFIDENCE = 60.0;

// Rekognition reads only JPEG and PNG.
const MODERATION_MIME_TYPES = ['image/jpeg', 'image/png'];

// One Rekognition client per request, created on first use. Short timeouts and one retry:
// a slow or throttled Rekognition must not hold "Seal capsule" for long.
function rekognition_client(): RekognitionClient
{
    static $client = null;
    return $client ??= new RekognitionClient([
        'region' => config('AWS_REGION', 'eu-central-1'),
        'http' => ['connect_timeout' => 2, 'timeout' => 5],
        'retries' => 1,
    ]);
}

// Names from MODERATION_BLOCKED found in the labels (as a label or as its parent).
// $labels - "ModerationLabels" from the DetectModerationLabels response.
function moderation_blocked_labels(array $labels): array
{
    $found = [];
    foreach ($labels as $label) {
        foreach ([$label['Name'] ?? '', $label['ParentName'] ?? ''] as $name) {
            if (in_array($name, MODERATION_BLOCKED, true)) {
                $found[$name] = true;
            }
        }
    }
    return array_keys($found);
}

// Blocked labels of an image ([] = allowed), or null if Rekognition could not check it.
function moderation_detect(RekognitionClient $client, string $bytes): ?array
{
    try {
        $result = $client->detectModerationLabels([
            'Image' => ['Bytes' => $bytes],
            'MinConfidence' => MODERATION_MIN_CONFIDENCE,
        ]);
    } catch (AwsException $e) {
        error_log(sprintf('Rekognition: %s: %s', $e->getAwsErrorCode() ?? 'error', $e->getAwsErrorMessage() ?? $e->getMessage()));
        return null;
    }
    return moderation_blocked_labels($result['ModerationLabels'] ?? []);
}

// Check an upload from validate_upload() before it goes to the public wall.
// Returns [] (allowed), a list of blocked labels, or null (could not check: the format is not
// JPEG/PNG or Rekognition failed). The caller keeps the capsule private unless it gets [].
function moderate_upload(array $upload): ?array
{
    if (config('MODERATION') !== 'rekognition') {
        return [];
    }
    if (!in_array($upload['mime'], MODERATION_MIME_TYPES, true)) {
        return null;
    }
    return moderation_detect(rekognition_client(), file_get_contents($upload['file']['tmp_name']));
}
