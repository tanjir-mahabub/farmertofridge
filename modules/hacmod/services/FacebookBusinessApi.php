<?php

namespace modules\hacmod\services;

use Craft;
use dwy\FacebookConversion\logger\CraftLogger;
use dwy\FacebookConversion\Plugin;
use FacebookAds\Api;
use FacebookAds\Object\ServerSide\CustomData;
use FacebookAds\Object\ServerSide\Event;
use FacebookAds\Object\ServerSide\EventRequest;
use FacebookAds\Object\ServerSide\UserData;
use Throwable;

class FacebookBusinessApi extends \dwy\FacebookConversion\services\FacebookBusinessApi
{
    public function __construct()
    {
        $settings = Plugin::getInstance()->getSettings();

        if (!$settings->getAccessToken()) {
            return;
        }

        try {
            // Disable SDK crash reporter to avoid php://stdout broken-pipe fatals.
            $this->api = Api::init(null, null, $settings->getAccessToken(), false);
            $this->api->setLogger(new CraftLogger());
        } catch (Throwable $exception) {
            $this->api = null;
            Craft::warning('Facebook API init failed: ' . $exception->getMessage(), __METHOD__);
        }
    }

    public function sendEvent($eventName, UserData $userData = null, CustomData $customData = null, $eventId = null)
    {
        $settings = Plugin::getInstance()->getSettings();
        $request = Craft::$app->getRequest();

        if (!$this->api || !$settings->getPixelId() || !$settings->getAccessToken()) {
            return;
        }

        if (!$userData) {
            $userData = $this->getUserData();
        }

        $event = (new Event())
            ->setEventName($eventName)
            ->setEventTime(time())
            ->setEventSourceUrl($request->getAbsoluteUrl())
            ->setActionSource('website')
            ->setUserData($userData)
            ->setCustomData($customData);

        if ($eventId) {
            $event->setEventId($eventId);
        }

        $eventRequest = (new EventRequest($settings->getPixelId()))
            ->setEvents([$event]);

        $testEventCode = $settings->getTestEventCode();
        if (!empty($testEventCode)) {
            $eventRequest->setTestEventCode($testEventCode);
        }

        try {
            $eventRequest->execute();
        } catch (Throwable $exception) {
            Craft::warning('Facebook event send failed: ' . $exception->getMessage(), __METHOD__);
        }
    }
}
