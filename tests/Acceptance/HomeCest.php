<?php

declare(strict_types=1);

namespace app\tests\Acceptance;

use app\tests\Support\AcceptanceTester;
use yii\helpers\Url;

final class HomeCest
{
    public function homeLinksToProjectTeam(AcceptanceTester $I): void
    {
        $I->amOnPage(Url::toRoute('/site/index'));
        $I->see('每支球队，都有自己的世界杯旅程', 'h1');
        $I->seeLink('关于我们');
        $I->click('关于我们');
        $I->see('关于我们', 'h1');
        $I->see('团队作业', 'h3');
    }
}
