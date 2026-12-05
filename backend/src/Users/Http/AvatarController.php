<?php

declare(strict_types=1);

namespace App\Users\Http;

use App\Media\CloudinaryService;
use App\Shared\Exception\PayloadTooLargeException;
use App\Shared\Exception\UnauthorizedException;
use App\Shared\Exception\ValidationException;
use App\Shared\Http\JsonResponder;
use App\Shared\Http\RequestAttributes;
use App\Users\User;
use App\Users\UserRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * POST and DELETE /me/avatar (spec 5.4 Settings > Profile). A photo is
 * re-encoded with GD before it leaves the server: that drops EXIF (location)
 * and anything that isn't pixels. Cloudinary crops it to 256 × 256 on the face.
 */
final class AvatarController
{
    private const MAX_BYTES = 5_242_880;
    private const MAX_SIDE = 1024;
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly UserRepository $users,
        private readonly CloudinaryService $cloudinary,
        private readonly MeController $me,
        private readonly JsonResponder $json,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function upload(Request $request, Response $response): Response
    {
        $user = $this->user($request);
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException(['file' => 'validation.required']);
        }
        if (($file->getSize() ?? 0) > self::MAX_BYTES) {
            throw new PayloadTooLargeException('me.avatar.too_large');
        }
        $path = $file->getStream()->getMetadata('uri');
        $mime = is_string($path) && is_file($path) ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false;
        $image = is_string($mime) && in_array($mime, self::TYPES, true) ? @imagecreatefromstring((string) file_get_contents($path)) : false;
        if ($image === false) {
            throw new ValidationException(['file' => 'me.avatar.invalid']);
        }

        $clean = $this->reencode($image);
        try {
            $asset = $this->cloudinary->uploadAvatar($clean, $user->uuid);
        } finally {
            @unlink($clean);
        }
        $this->users->update($user->id, ['avatar_public_id' => $asset['public_id']]);

        return $this->json->success($response, $this->me->me($this->users->findById($user->id) ?? $user));
    }

    public function delete(Request $request, Response $response): Response
    {
        $user = $this->user($request);
        if ($user->avatarPublicId !== null) {
            try {
                $this->cloudinary->delete($user->avatarPublicId);
            } catch (Throwable $exception) {
                // The photo stays in storage; the profile no longer shows it.
                $this->logger->warning('Avatar could not be deleted from Cloudinary.', ['exception' => $exception::class]);
            }
            $this->users->update($user->id, ['avatar_public_id' => null]);
        }

        return $this->json->success($response, $this->me->me($this->users->findById($user->id) ?? $user));
    }

    /** At most 1024 px on the long side, as a JPEG on white (transparent PNGs stay clean). */
    private function reencode(\GdImage $image): string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        $path = tempnam(sys_get_temp_dir(), 'skimr-avatar-');
        if ($path === false || !imagejpeg($canvas, $path, 88)) {
            throw new \RuntimeException('The photo could not be prepared.');
        }

        return $path;
    }

    private function user(Request $request): User
    {
        $user = $request->getAttribute(RequestAttributes::USER);

        return $user instanceof User ? $user : throw new UnauthorizedException();
    }
}
