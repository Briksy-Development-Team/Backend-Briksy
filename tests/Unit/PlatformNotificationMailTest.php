<?php

namespace Tests\Unit;

use App\Notifications\PlatformNotification;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformNotificationMailTest extends TestCase
{
    #[DataProvider('actionUrls')]
    public function test_email_links_use_the_frontend_url(string $actionUrl, string $expected): void
    {
        config(['app.frontend_url' => 'https://briksy.test/', 'app.name' => 'Briksy']);

        $mail = (new PlatformNotification([
            'title' => 'User invited',
            'message' => 'Staff member invited.',
            'action_url' => $actionUrl,
        ]))->toMail(new \stdClass());

        $this->assertSame($expected, $mail->actionUrl);

        $html = (string) $mail->render();
        $this->assertStringContainsString($expected, $html);
        $this->assertStringNotContainsString('localhost:3000', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }

    public static function actionUrls(): array
    {
        return [
            'staff invite' => ['/admin/users', 'https://briksy.test/admin/users'],
            'pricing inquiry' => ['/super-admin/pricing-inquiries/INQ-000029', 'https://briksy.test/super-admin/pricing-inquiries/INQ-000029'],
            'already absolute' => ['https://example.test/page', 'https://example.test/page'],
        ];
    }

    public function test_current_frontend_setting_wins_over_the_legacy_one(): void
    {
        $env = Env::getRepository();
        $original = [$env->get('FRONTEND_APP_URL'), $env->get('FRONTEND_URL')];

        try {
            $_SERVER['FRONTEND_APP_URL'] = $_ENV['FRONTEND_APP_URL'] = 'https://briksy.test';
            $_SERVER['FRONTEND_URL'] = $_ENV['FRONTEND_URL'] = 'http://localhost:3000';
            $this->assertSame('https://briksy.test', (require config_path('app.php'))['frontend_url']);

            $_SERVER['FRONTEND_APP_URL'] = $_ENV['FRONTEND_APP_URL'] = '';
            $this->assertSame('http://localhost:3000', (require config_path('app.php'))['frontend_url']);
        } finally {
            foreach (['FRONTEND_APP_URL', 'FRONTEND_URL'] as $i => $key) {
                if ($original[$i] === null) {
                    unset($_SERVER[$key], $_ENV[$key]);
                } else {
                    $_SERVER[$key] = $_ENV[$key] = $original[$i];
                }
            }
        }
    }
}
