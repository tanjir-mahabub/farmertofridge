<?php

namespace modules\hacmod\controllers;
use Craft;
use craft\web\Controller;
use craft\elements\Entry;

class VendorController extends Controller
{

    public function actionSave()
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $request = Craft::$app->getRequest();
        $params = $request->getBodyParams();
        
        //check if vendor ID has been given
        if (!isset($params["id"])) { return null; }

        //get user vendor
        $vendor = Craft::$app->getUser()->getIdentity()->vendorId->one() ?? false;

        //check vendor ID matches requested ID
        if ($vendor->id != $params["id"]) { return null; }

        //Update vendor settings
        $vendor->title = $request->getBodyParam('title', $vendor->title);
        $vendor->setFieldValuesFromRequest('fields');

        if ($vendor->validate()) {

            $success = Craft::$app->elements->saveElement($vendor);
            
            if (!$success) {
                return null;
                Craft::error('Couldn’t save the entry "'.$vendor->title.'"', __METHOD__);
            }
            else {
                return null;
            }
        } else {
            Craft::$app->getUrlManager()->setRouteParams([
            'vendor' => $vendor
            ]);
        }
    }
}


?>