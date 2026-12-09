<?php

declare(strict_types=1);

namespace App\Tests\Functional\Face;

use App\Integration\Core\FaceRecognition\FaceRecognitionClient;

class FaceRecognitionClientMock extends FaceRecognitionClient
{
    /** @var array<array{box: array{x: float, y: float, w: float, h: float}, confidence: float, embedding: float[], age?: int, gender?: string}> */
    private array $faces = [];
    /** @var list<string> */
    private array $calls = [];

    public function __construct()
    {
    }

    /**
     * @param array<array{box: array{x: float, y: float, w: float, h: float}, confidence: float, embedding: float[], age?: int, gender?: string}> $faces
     */
    public function setFaces(array $faces): void
    {
        $this->faces = $faces;
    }

    public function detectFaces(string $path): array
    {
        $this->calls[] = $path;

        return [
            'model' => 'mock',
            'dim' => count($this->faces[0]['embedding'] ?? []),
            'width' => 100,
            'height' => 100,
            'faces' => $this->faces,
        ];
    }

    /**
     * @return list<string>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }
}
