<?php
/**
 * WorldCup Journey - Web 根外课程文件存储、替换与路径边界检查。
 * 模块：A 作业下载；负责人：A。
 * 依赖：ProjectDocument、FileHelper、data/team 与 data/personal。
 * 最近修改：2026-11-10。
 */
declare(strict_types=1);
namespace app\services;

use app\models\ProjectDocument;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\JsonExpression;
use yii\helpers\FileHelper;
use yii\web\NotFoundHttpException;

class DocumentStorageService
{
    public const BUNDLE_MANIFESTS = [
        'a-documents-manifest.json', 'b-documents-manifest.json', 'c-documents-manifest.json', 'd-documents-manifest.json',
    ];

    /** @phpstan-return ($allowMissing is true ? string|null : string) */
    public function resolve(ProjectDocument $document, bool $allowMissing = false): ?string
    {
        $directory = $document->document_type === 'TEAM' ? 'team' : 'personal';
        $relative = (string) $document->relative_path;
        if (!preg_match('~\A' . $directory . '/[a-f0-9]{32}\.([a-z0-9]+)\z~', $relative, $match)
            || !in_array($match[1], ProjectDocument::EXTENSIONS, true)) {
            throw new NotFoundHttpException('文件不可用');
        }
        $root = realpath(Yii::getAlias('@app/data/' . $directory));
        $candidate = Yii::getAlias('@app/data/') . $relative;
        $path = realpath($candidate);
        if ($allowMissing && $path === false && !is_link($candidate)) {
            return null;
        }
        if ($root === false || $path === false || !is_file($path)
            || !str_starts_with(strtolower($path), strtolower($root . DIRECTORY_SEPARATOR))) {
            throw new NotFoundHttpException('文件不存在或已移除');
        }
        return $path;
    }

    /** 在登记或下架附件的事务中调用，同一团队的操作共用行锁。 */
    public function lockRetiredPaths(int $teamId): array
    {
        $team = Yii::$app->db->createCommand(
            'SELECT [[retired_document_paths]] FROM {{%project_team}} WHERE [[id]] = :id FOR UPDATE',
            [':id' => $teamId]
        )->queryOne();
        if ($team === false) {
            throw new RuntimeException('作业所属团队已不存在。');
        }
        return json_decode($team['retired_document_paths'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    }

    private function retireBundledDocument(ProjectDocument $document): bool
    {
        $path = $document->relative_path;
        foreach (self::BUNDLE_MANIFESTS as $manifest) {
            $bundle = json_decode(file_get_contents(Yii::getAlias('@app/data/' . $manifest)), true, 512, JSON_THROW_ON_ERROR);
            $entries = array_merge($bundle['documents'], $bundle['superseded_documents'] ?? []);
            if (in_array($path, array_column($entries, 'relative_path'), true)) {
                $teamId = (int) $document->project_team_id;
                $retired = $this->lockRetiredPaths($teamId);
                if (!in_array($path, $retired, true)) {
                    $retired[] = $path;
                    Yii::$app->db->createCommand()->update('project_team', [
                        'retired_document_paths' => new JsonExpression($retired),
                    ], ['id' => $teamId])->execute();
                }
                return true;
            }
        }
        return false;
    }

    /** 上传文件只复制；CLI 导入时不会移动或删除个人作业原文件。 */
    public function save(ProjectDocument $document): bool
    {
        if (!$document->validate()) {
            return false;
        }
        $newPath = null;
        $oldPath = null;
        $old = $document->isNewRecord ? null : ProjectDocument::findOne($document->id);
        $replace = $document->uploadFile !== null
            || ($old !== null && $old->document_type !== $document->document_type);
        try {
            if ($old !== null && $replace) {
                try {
                    $oldPath = $this->resolve($old);
                } catch (NotFoundHttpException $exception) {
                    if ($document->uploadFile === null) {
                        $document->addError('uploadFile', '原文件已缺失，请重新上传');
                        return false;
                    }
                }
            }
            if ($replace) {
                $directory = $document->document_type === 'TEAM' ? 'team' : 'personal';
                $extension = $document->uploadFile?->extension ?? pathinfo((string) $old->relative_path, PATHINFO_EXTENSION);
                $relative = $directory . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
                FileHelper::createDirectory(Yii::getAlias('@app/data/' . $directory));
                $newPath = Yii::getAlias('@app/data/') . $relative;
                $saved = $document->uploadFile !== null
                    ? $document->uploadFile->saveAs($newPath, false)
                    : copy($oldPath, $newPath);
                if (!$saved) {
                    throw new RuntimeException('文件保存失败');
                }
                $document->relative_path = $relative;
                if ($document->uploadFile !== null) {
                    $name = basename(str_replace('\\', '/', $document->uploadFile->name));
                    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? 'document.' . $extension;
                    $document->original_name = mb_substr($name, 0, 255, 'UTF-8');
                }
                $document->file_size = filesize($newPath);
                $document->uploaded_at = gmdate('Y-m-d H:i:s');
            }
            $retainOriginal = Yii::$app->db->transaction(function () use ($document, $old, $replace): bool {
                $bundled = $old !== null && $replace && $this->retireBundledDocument($old);
                if (!$document->save(false)) {
                    throw new RuntimeException('文件记录保存失败');
                }
                return $bundled;
            });
        } catch (Throwable $exception) {
            if ($newPath !== null && is_file($newPath)) {
                unlink($newPath);
            }
            Yii::error(['operation' => 'save-project-document', 'exception' => $exception], self::class);
            $document->addError('uploadFile', '保存失败，请确认文件及所属团队仍然有效后重试');
            return false;
        }
        if (!$retainOriginal && $oldPath !== null && is_file($oldPath) && !unlink($oldPath)) {
            Yii::warning(['operation' => 'remove-replaced-document', 'document_id' => $document->id], self::class);
        }
        return true;
    }

    public function delete(ProjectDocument $document): void
    {
        try {
            $path = $this->resolve($document);
        } catch (NotFoundHttpException $exception) {
            $path = null;
        }
        $retainOriginal = Yii::$app->db->transaction(function () use ($document): bool {
            $bundled = $this->retireBundledDocument($document);
            if ($document->delete() !== 1) {
                throw new RuntimeException('作业记录已变更，无法删除。');
            }
            return $bundled;
        });
        if (!$retainOriginal && $path !== null && is_file($path) && !unlink($path)) {
            Yii::warning(['operation' => 'remove-deleted-document', 'document_id' => $document->id], self::class);
        }
    }
}
