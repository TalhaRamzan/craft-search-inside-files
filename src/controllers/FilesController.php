<?php

namespace talharamzan\searchinsidefiles\controllers;

use Craft;
use craft\web\Controller;
use talharamzan\searchinsidefiles\jobs\IndexAll;
use talharamzan\searchinsidefiles\utilities\FilesUtility;
use yii\web\Response;

class FilesController extends Controller
{
    public function actionIndex(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('utility:' . FilesUtility::id());

        Craft::$app->getQueue()->push(new IndexAll(['force' => (bool)$this->request->getBodyParam('force')]));

        return $this->asSuccess(Craft::t('search-inside-files', 'Files queued.'));
    }
}
