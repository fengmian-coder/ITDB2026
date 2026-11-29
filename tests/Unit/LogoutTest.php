<?php

declare(strict_types=1);

namespace app\tests\Unit;

use app\models\AdminUser;
use backend\controllers\AuthController;
use Yii;
use yii\helpers\Url;
use yii\web\User;

final class LogoutTest extends \Codeception\Test\Unit
{
    public function testAdminLogoutClearsIdentityAndRedirectsHome(): void
    {
        $user = new User(['identityClass' => AdminUser::class, 'enableSession' => false]);
        $user->setIdentity($this->createMock(AdminUser::class));
        Yii::$app->set('user', $user);
        self::assertFalse($user->isGuest);

        $response = (new AuthController('auth', Yii::$app))->actionLogout();

        self::assertTrue($user->isGuest);
        self::assertSame(302, $response->statusCode);
        self::assertSame(Url::home(true), $response->headers->get('Location'));
    }
}
