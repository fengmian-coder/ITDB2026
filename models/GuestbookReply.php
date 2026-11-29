<?php
/** WorldCup Journey | D | One administrator reply per message. */

namespace app\models;

use yii\db\ActiveRecord;

/**
 * @property int|string $message_id
 * @property int|string $admin_user_id
 */
class GuestbookReply extends ActiveRecord
{
    public static function tableName(): string
    {
        return 'guestbook_reply';
    }

    public function rules(): array
    {
        return [
            ['content', 'trim'],
            ['content', 'required'],
            ['content', 'string', 'max' => 2000],
        ];
    }
}
