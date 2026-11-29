<?php

declare(strict_types=1);

namespace app\tests\Unit;

use frontend\controllers\SiteController;
use Yii;
use yii\helpers\Url;

final class LoginTest extends \Codeception\Test\Unit
{
    public function testLegacyLoginRedirectsToAdminLogin(): void
    {
        $controller = new SiteController('site', Yii::$app, Yii::$app->mailer);
        $response = $controller->actionLogin();

        self::assertSame(302, $response->statusCode);
        self::assertSame(Url::toRoute(['/auth/login'], true), $response->headers->get('Location'));
    }
}
