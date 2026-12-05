<?php

declare(strict_types=1);

namespace App\Tests\Users;

use App\Media\CloudinaryService;
use App\Shared\Clock\FrozenClock;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\FakePsr18Client;
use App\Users\User;
use App\Users\UserPresenter;
use Cloudinary\Cloudinary;
use GuzzleHttp\Psr7\Response;
use Slim\Psr7\UploadedFile;

/** Settings: profile photo and "download my data" (spec 5.4). */
final class SettingsEndpointsTest extends P2DatabaseTestCase
{
    private FakePsr18Client $cloud;

    protected function setUp(): void
    {
        $this->cloud = new FakePsr18Client([]);
        parent::setUp();
    }

    protected function p2Overrides(): array
    {
        $cloudinary = new Cloudinary('cloudinary://test_key:test_secret@test_cloud');
        $cloudinary->setHttpClient($this->cloud);

        return [
            CloudinaryService::class => new CloudinaryService($cloudinary, new FrozenClock(self::NOW), 'skimr-test'),
            UserPresenter::class => new UserPresenter('test_cloud'),
        ];
    }

    public function testAPhotoIsReencodedUploadedShownAndRemoved(): void
    {
        $user = $this->createUser();
        $publicId = 'skimr-test/avatars/' . $user->uuid;
        $this->cloud->queue(
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['public_id' => $publicId, 'bytes' => 900, 'format' => 'jpg', 'resource_type' => 'image'], JSON_THROW_ON_ERROR)),
            new Response(200, ['Content-Type' => 'application/json'], '{"result":"ok"}'),
        );

        $response = $this->uploadPhoto($user, $this->png());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $me = self::json($response)['data'];
        self::assertMatchesRegularExpression('~^https://res\.cloudinary\.com/test_cloud/image/upload/v\d+/' . preg_quote($publicId, '~') . '$~', $me['avatar_url']);
        $sent = (string) $this->cloud->requests[0]->getBody();
        self::assertStringNotContainsString("\x89PNG", $sent, 'the original file never leaves the server');
        self::assertStringContainsString("\xFF\xD8\xFF", $sent, 'a re-encoded JPEG is uploaded');
        self::assertStringContainsString('avatars', $sent);

        $removed = $this->callAs($user, 'DELETE', '/api/v1/me/avatar');
        self::assertSame(200, $removed->getStatusCode());
        self::assertNull(self::json($removed)['data']['avatar_url']);
    }

    public function testOnlyImagesAreAccepted(): void
    {
        $user = $this->createUser();
        $path = (string) tempnam(sys_get_temp_dir(), 'notimg');
        file_put_contents($path, '%PDF-1.4 not a photo');
        $response = $this->uploadPhoto($user, $path);
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('file', self::json($response)['error']['fields']);
        self::assertSame([], $this->cloud->requests);
    }

    public function testMyDataDownloadsAsJsonWithOwnProjectsOnly(): void
    {
        $user = $this->createUser();
        $this->createProject($user, 'My thesis');
        $this->createProject($this->createUser(), 'Someone else');

        $response = $this->callAs($user, 'GET', '/api/v1/me/export');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('attachment; filename="skimr-data-', $response->getHeaderLine('Content-Disposition'));
        $body = (string) $response->getBody();
        $data = json_decode($body, true);
        self::assertSame($user->email, $data['profile']['email']);
        self::assertSame(['My thesis'], array_column($data['projects'], 'title'));
        self::assertStringNotContainsString('password_hash', $body);
        self::assertStringNotContainsString('refresh_token', $body);
        self::assertStringNotContainsString('"id": ' . $user->id . ',', $body, 'no internal ids');
    }

    private function uploadPhoto(User $user, string $path): \Psr\Http\Message\ResponseInterface
    {
        $file = new UploadedFile($path, 'me.png', 'image/png', (int) filesize($path));
        $request = $this->buildRequest('POST', '/api/v1/me/avatar', ['Authorization' => $this->bearer($user)])
            ->withUploadedFiles(['file' => $file]);

        return $this->app()->handle($request);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 15, 118, 110));
        $path = (string) tempnam(sys_get_temp_dir(), 'png');
        imagepng($image, $path);

        return $path;
    }
}
