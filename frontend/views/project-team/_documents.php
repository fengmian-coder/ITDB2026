<?php
/** WorldCup Journey - 团队及个人作业共用下载列表，沿用受控下载路由。 */
declare(strict_types=1);

use yii\helpers\Html;

/** @var array<array{title: string, documents: app\models\ProjectDocument[]}> $documentGroups */
/** @var string $emptyMessage */
/** @var string $headingTag */
?>
<div class="project-documents">
    <?php foreach ($documentGroups as $group):
        $displayTitle = $group['title'];
        if (isset($ownerName)) {
            $displayTitle = preg_replace('/\A个人作业\s*(\d+)(?:[：:]\s*' . preg_quote($ownerName, '/') . ')?\z/u', '作业 $1', $displayTitle) ?? $displayTitle;
        }
        $multiple = count($group['documents']) > 1;
        $links = [];
        $details = [];
        foreach ($group['documents'] as $document) {
            $format = strtoupper(pathinfo($document->original_name, PATHINFO_EXTENSION));
            $details[] = Html::encode($format) . ' · ' . Yii::$app->formatter->asShortSize($document->file_size, 1);
            $links[] = Html::a($multiple ? '下载 ' . Html::encode($format) : '下载 ↓',
                ['/document/download', 'id' => $document->id], [
                    'class' => 'btn btn-outline-success',
                    'aria-label' => '下载 ' . $displayTitle . '（' . $format . '）',
                    'title' => $document->original_name,
                ]);
        }
    ?>
        <article class="project-document">
            <div>
                <?= Html::tag($headingTag, Html::encode($displayTitle), ['class' => 'project-document-title']) ?>
                <p class="project-document-meta"><?= implode(' / ', $details) ?></p>
            </div>
            <div class="d-flex flex-wrap gap-2 flex-shrink-0"><?= implode('', $links) ?></div>
        </article>
    <?php endforeach ?>
    <?php if ($documentGroups === []): ?>
        <div class="project-assignment-empty"><p><?= Html::encode($emptyMessage) ?></p></div>
    <?php endif ?>
</div>
