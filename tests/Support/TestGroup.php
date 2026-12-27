<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests\Support;

use HiTechCloud\Reseller\Action;
use HiTechCloud\Reseller\ActionResult;
use HiTechCloud\Reseller\ApiClient;
use HiTechCloud\Reseller\ServiceGroup;

final class TestGroup extends ServiceGroup
{
    public function slug(): string
    {
        return 'test';
    }

    public function title(): array
    {
        return self::t('Thử', 'Test');
    }

    public function actions(): array
    {
        return [
            new Action('reboot', self::t('Khởi động lại', 'Reboot'), [['POST /service/@id/reboot']], self::simple('POST', '/service/@id/reboot')),
            new Action('admin_only', self::t('Chỉ admin', 'Admin only'), [['POST /service/@id/reset']],
                static fn (ApiClient $api, int $id): ActionResult => ActionResult::ok('done'), false),
            new Action('rename', self::t('Đổi tên', 'Rename'), [['PUT /service/@id/label']],
                static function (ApiClient $api, int $id, array $in): ActionResult {
                    $api->put('/service/' . $id . '/label', ['label' => $in['label']]);

                    return ActionResult::ok('renamed');
                }, true, false, [Action::input('label', self::t('Tên', 'Label'))]),
        ];
    }
}
