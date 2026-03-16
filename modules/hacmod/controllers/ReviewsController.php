<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\web\Controller;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

class ReviewsController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    /**
     * Submit a new review for a farm.
     */
    public function actionSubmit(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new ForbiddenHttpException('You must be logged in to leave a review.');
        }

        $farmId = (int) $request->getBodyParam('farmId');
        $ratingOverall = (int) $request->getBodyParam('ratingOverall');
        $ratingQuality = $request->getBodyParam('ratingQuality');
        $ratingShipping = $request->getBodyParam('ratingShipping');
        $title = $request->getBodyParam('title');
        $body = $request->getBodyParam('body');
        $isPublic = (int) ($request->getBodyParam('isPublic', 1));

        // Validate rating
        if ($ratingOverall < 1 || $ratingOverall > 5) {
            Craft::$app->getSession()->setError('Please select an overall rating between 1 and 5.');
            return $this->redirectToPostedUrl();
        }

        // Verified purchase check — customer must have a completed order with products from this farm
        if (!$this->_hasVerifiedPurchase($user->id, $farmId)) {
            Craft::$app->getSession()->setError('You can only review farms you have purchased from.');
            return $this->redirectToPostedUrl();
        }

        // Check if user already reviewed this farm
        $existing = (new Query())
            ->from('{{%farm_reviews}}')
            ->where(['farmId' => $farmId, 'customerId' => $user->id])
            ->exists();

        if ($existing) {
            Craft::$app->getSession()->setError('You have already reviewed this farm.');
            return $this->redirectToPostedUrl();
        }

        // Find the most recent completed order from this farm
        $orderId = (new Query())
            ->select('o.id')
            ->from('{{%hc_wc_orderlists}} ol')
            ->innerJoin('{{%commerce_orders}} o', 'o.id = ol.orderId')
            ->where(['ol.farm_id' => $farmId])
            ->andWhere(['o.customerId' => $user->id])
            ->andWhere(['o.isCompleted' => 1])
            ->orderBy(['o.dateOrdered' => SORT_DESC])
            ->scalar();

        $now = date('Y-m-d H:i:s');

        Craft::$app->db->createCommand()->insert('{{%farm_reviews}}', [
            'farmId' => $farmId,
            'customerId' => $user->id,
            'orderId' => $orderId ?: null,
            'ratingOverall' => $ratingOverall,
            'ratingQuality' => $ratingQuality ? (int) $ratingQuality : null,
            'ratingShipping' => $ratingShipping ? (int) $ratingShipping : null,
            'title' => $title ? trim($title) : null,
            'body' => $body ? trim($body) : null,
            'isPublic' => $isPublic,
            'status' => 'approved',
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ])->execute();

        Craft::$app->getSession()->setNotice('Your review has been submitted.');
        return $this->redirectToPostedUrl();
    }

    /**
     * Update an existing review (own review only).
     */
    public function actionUpdate(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new ForbiddenHttpException('You must be logged in.');
        }

        $reviewId = (int) $request->getBodyParam('reviewId');

        $review = (new Query())
            ->from('{{%farm_reviews}}')
            ->where(['id' => $reviewId, 'customerId' => $user->id])
            ->one();

        if (!$review) {
            Craft::$app->getSession()->setError('Review not found.');
            return $this->redirectToPostedUrl();
        }

        $ratingOverall = (int) $request->getBodyParam('ratingOverall');
        if ($ratingOverall < 1 || $ratingOverall > 5) {
            Craft::$app->getSession()->setError('Please select an overall rating between 1 and 5.');
            return $this->redirectToPostedUrl();
        }

        $ratingQuality = $request->getBodyParam('ratingQuality');
        $ratingShipping = $request->getBodyParam('ratingShipping');

        Craft::$app->db->createCommand()->update('{{%farm_reviews}}', [
            'ratingOverall' => $ratingOverall,
            'ratingQuality' => $ratingQuality ? (int) $ratingQuality : null,
            'ratingShipping' => $ratingShipping ? (int) $ratingShipping : null,
            'title' => trim($request->getBodyParam('title', '')),
            'body' => trim($request->getBodyParam('body', '')),
            'isPublic' => (int) ($request->getBodyParam('isPublic', 1)),
            'dateUpdated' => date('Y-m-d H:i:s'),
        ], ['id' => $reviewId])->execute();

        Craft::$app->getSession()->setNotice('Your review has been updated.');
        return $this->redirectToPostedUrl();
    }

    /**
     * Delete own review.
     */
    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new ForbiddenHttpException('You must be logged in.');
        }

        $reviewId = (int) Craft::$app->getRequest()->getBodyParam('reviewId');

        $review = (new Query())
            ->from('{{%farm_reviews}}')
            ->where(['id' => $reviewId, 'customerId' => $user->id])
            ->one();

        if (!$review) {
            Craft::$app->getSession()->setError('Review not found.');
            return $this->redirectToPostedUrl();
        }

        // Delete reply first if exists
        Craft::$app->db->createCommand()
            ->delete('{{%farm_review_replies}}', ['reviewId' => $reviewId])
            ->execute();

        Craft::$app->db->createCommand()
            ->delete('{{%farm_reviews}}', ['id' => $reviewId])
            ->execute();

        Craft::$app->getSession()->setNotice('Your review has been deleted.');
        return $this->redirectToPostedUrl();
    }

    /**
     * Farm owner adds a reply to a review.
     */
    public function actionReply(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new ForbiddenHttpException('You must be logged in.');
        }

        $reviewId = (int) $request->getBodyParam('reviewId');
        $body = trim($request->getBodyParam('body', ''));

        if (empty($body)) {
            Craft::$app->getSession()->setError('Reply cannot be empty.');
            return $this->redirectToPostedUrl();
        }

        // Get the review to find the farm
        $review = (new Query())
            ->from('{{%farm_reviews}}')
            ->where(['id' => $reviewId])
            ->one();

        if (!$review) {
            Craft::$app->getSession()->setError('Review not found.');
            return $this->redirectToPostedUrl();
        }

        // Verify user owns this farm
        if (!$this->_userOwnsFarm($user, (int) $review['farmId'])) {
            throw new ForbiddenHttpException('You do not have permission to reply to this review.');
        }

        // Check if reply already exists
        $existingReply = (new Query())
            ->from('{{%farm_review_replies}}')
            ->where(['reviewId' => $reviewId])
            ->exists();

        if ($existingReply) {
            Craft::$app->getSession()->setError('A reply already exists for this review.');
            return $this->redirectToPostedUrl();
        }

        $now = date('Y-m-d H:i:s');

        Craft::$app->db->createCommand()->insert('{{%farm_review_replies}}', [
            'reviewId' => $reviewId,
            'userId' => $user->id,
            'body' => $body,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ])->execute();

        Craft::$app->getSession()->setNotice('Your reply has been posted.');
        return $this->redirectToPostedUrl();
    }

    /**
     * Farm owner deletes their reply.
     */
    public function actionDeleteReply(): Response
    {
        $this->requirePostRequest();
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new ForbiddenHttpException('You must be logged in.');
        }

        $replyId = (int) Craft::$app->getRequest()->getBodyParam('replyId');

        $reply = (new Query())
            ->from('{{%farm_review_replies}}')
            ->where(['id' => $replyId, 'userId' => $user->id])
            ->one();

        if (!$reply) {
            Craft::$app->getSession()->setError('Reply not found.');
            return $this->redirectToPostedUrl();
        }

        Craft::$app->db->createCommand()
            ->delete('{{%farm_review_replies}}', ['id' => $replyId])
            ->execute();

        Craft::$app->getSession()->setNotice('Your reply has been deleted.');
        return $this->redirectToPostedUrl();
    }

    /**
     * Farm owner edits a customer review.
     */
    public function actionFarmEdit(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new ForbiddenHttpException('You must be logged in.');
        }

        $reviewId = (int) $request->getBodyParam('reviewId');

        $review = (new Query())
            ->from('{{%farm_reviews}}')
            ->where(['id' => $reviewId])
            ->one();

        if (!$review) {
            Craft::$app->getSession()->setError('Review not found.');
            return $this->redirectToPostedUrl();
        }

        if (!$this->_userOwnsFarm($user, (int) $review['farmId'])) {
            throw new ForbiddenHttpException('You do not have permission to edit this review.');
        }

        $ratingOverall = (int) $request->getBodyParam('ratingOverall');
        if ($ratingOverall < 1 || $ratingOverall > 5) {
            Craft::$app->getSession()->setError('Please select an overall rating between 1 and 5.');
            return $this->redirectToPostedUrl();
        }

        $ratingQuality = $request->getBodyParam('ratingQuality');
        $ratingShipping = $request->getBodyParam('ratingShipping');
        $status = $request->getBodyParam('status', 'approved');
        $allowedStatuses = ['approved', 'pending', 'rejected'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'approved';
        }

        Craft::$app->db->createCommand()->update('{{%farm_reviews}}', [
            'ratingOverall' => $ratingOverall,
            'ratingQuality' => $ratingQuality ? (int) $ratingQuality : null,
            'ratingShipping' => $ratingShipping ? (int) $ratingShipping : null,
            'title' => trim($request->getBodyParam('title', '')),
            'body' => trim($request->getBodyParam('body', '')),
            'isPublic' => (int) ($request->getBodyParam('isPublic', 1)),
            'status' => $status,
            'dateUpdated' => date('Y-m-d H:i:s'),
        ], ['id' => $reviewId])->execute();

        Craft::$app->getSession()->setNotice('Review has been updated.');
        return $this->redirectToPostedUrl();
    }

    /**
     * CP: List all reviews.
     */
    public function actionCpIndex(): Response
    {
        $this->requireCpRequest();

        $query = (new Query())
            ->select(['r.*', 'rr.id AS replyId', 'rr.body AS replyBody'])
            ->from('{{%farm_reviews}} r')
            ->leftJoin('{{%farm_review_replies}} rr', 'rr.reviewId = r.id')
            ->orderBy(['r.dateCreated' => SORT_DESC]);

        $filterFarm = Craft::$app->getRequest()->getQueryParam('farmId');
        $filterStatus = Craft::$app->getRequest()->getQueryParam('status');

        if ($filterFarm) {
            $query->andWhere(['r.farmId' => (int) $filterFarm]);
        }
        if ($filterStatus) {
            $query->andWhere(['r.status' => $filterStatus]);
        }

        $reviews = $query->all();

        // Gather farm and customer info
        $farmIds = array_unique(array_column($reviews, 'farmId'));
        $customerIds = array_unique(array_column($reviews, 'customerId'));

        $farms = [];
        if ($farmIds) {
            $farmEntries = \craft\elements\Entry::find()
                ->section('businesses')
                ->type('farm')
                ->id($farmIds)
                ->all();
            foreach ($farmEntries as $f) {
                $farms[$f->id] = $f->title;
            }
        }

        $customers = [];
        if ($customerIds) {
            $userRecords = \craft\elements\User::find()
                ->id($customerIds)
                ->all();
            foreach ($userRecords as $u) {
                $customers[$u->id] = ($u->firstName ?? '') . ' ' . ($u->lastName ?? '');
            }
        }

        // All farms for filter dropdown
        $allFarms = \craft\elements\Entry::find()
            ->section('businesses')
            ->type('farm')
            ->orderBy('title')
            ->all();

        return $this->renderTemplate('hacmod/farm-reviews/index', [
            'reviews' => $reviews,
            'farms' => $farms,
            'customers' => $customers,
            'allFarms' => $allFarms,
            'filterFarm' => $filterFarm,
            'filterStatus' => $filterStatus,
        ]);
    }

    /**
     * CP: Edit a single review.
     */
    public function actionCpEdit(int $reviewId): Response
    {
        $this->requireCpRequest();

        $review = (new Query())
            ->select(['r.*', 'rr.id AS replyId', 'rr.body AS replyBody', 'rr.dateCreated AS replyDate'])
            ->from('{{%farm_reviews}} r')
            ->leftJoin('{{%farm_review_replies}} rr', 'rr.reviewId = r.id')
            ->where(['r.id' => $reviewId])
            ->one();

        if (!$review) {
            throw new BadRequestHttpException('Review not found.');
        }

        $farm = \craft\elements\Entry::find()
            ->section('businesses')
            ->type('farm')
            ->id($review['farmId'])
            ->one();

        $customer = \craft\elements\User::find()
            ->id($review['customerId'])
            ->one();

        return $this->renderTemplate('hacmod/farm-reviews/edit', [
            'review' => $review,
            'farm' => $farm,
            'customer' => $customer,
        ]);
    }

    /**
     * CP: Save review edits.
     */
    public function actionCpSave(): Response
    {
        $this->requirePostRequest();
        $this->requireCpRequest();

        $request = Craft::$app->getRequest();
        $reviewId = (int) $request->getBodyParam('reviewId');

        $review = (new Query())
            ->from('{{%farm_reviews}}')
            ->where(['id' => $reviewId])
            ->one();

        if (!$review) {
            throw new BadRequestHttpException('Review not found.');
        }

        $ratingOverall = (int) $request->getBodyParam('ratingOverall');
        if ($ratingOverall < 1 || $ratingOverall > 5) {
            Craft::$app->getSession()->setError('Please select an overall rating between 1 and 5.');
            return $this->redirect("farm-reviews/edit/{$reviewId}");
        }

        $ratingQuality = $request->getBodyParam('ratingQuality');
        $ratingShipping = $request->getBodyParam('ratingShipping');
        $status = $request->getBodyParam('status', 'approved');
        $allowedStatuses = ['approved', 'pending', 'rejected'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'approved';
        }

        Craft::$app->db->createCommand()->update('{{%farm_reviews}}', [
            'ratingOverall' => $ratingOverall,
            'ratingQuality' => $ratingQuality ? (int) $ratingQuality : null,
            'ratingShipping' => $ratingShipping ? (int) $ratingShipping : null,
            'title' => trim($request->getBodyParam('title', '')),
            'body' => trim($request->getBodyParam('body', '')),
            'isPublic' => (int) ($request->getBodyParam('isPublic', 1)),
            'status' => $status,
            'dateUpdated' => date('Y-m-d H:i:s'),
        ], ['id' => $reviewId])->execute();

        // Handle reply
        $replyBody = trim($request->getBodyParam('replyBody', ''));
        $existingReply = (new Query())
            ->from('{{%farm_review_replies}}')
            ->where(['reviewId' => $reviewId])
            ->one();

        if (!empty($replyBody)) {
            $now = date('Y-m-d H:i:s');
            if ($existingReply) {
                Craft::$app->db->createCommand()->update('{{%farm_review_replies}}', [
                    'body' => $replyBody,
                    'dateUpdated' => $now,
                ], ['id' => $existingReply['id']])->execute();
            } else {
                Craft::$app->db->createCommand()->insert('{{%farm_review_replies}}', [
                    'reviewId' => $reviewId,
                    'userId' => Craft::$app->getUser()->getIdentity()->id,
                    'body' => $replyBody,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                ])->execute();
            }
        } elseif ($existingReply) {
            Craft::$app->db->createCommand()
                ->delete('{{%farm_review_replies}}', ['id' => $existingReply['id']])
                ->execute();
        }

        Craft::$app->getSession()->setNotice('Review saved.');
        return $this->redirect('farm-reviews');
    }

    /**
     * Check if user has a completed order from the given farm.
     */
    private function _hasVerifiedPurchase(int $userId, int $farmId): bool
    {
        return (new Query())
            ->from('{{%hc_wc_orderlists}} ol')
            ->innerJoin('{{%commerce_orders}} o', 'o.id = ol.orderId')
            ->where(['ol.farm_id' => $farmId])
            ->andWhere(['o.customerId' => $userId])
            ->andWhere(['o.isCompleted' => 1])
            ->exists();
    }

    /**
     * Check if user owns the given farm (via vendor relation).
     */
    private function _userOwnsFarm($user, int $farmId): bool
    {
        // Admin can always reply
        if ($user->admin) {
            return true;
        }

        $vendorRelation = $user->vendorId;
        if (!$vendorRelation) {
            return false;
        }

        $vendor = null;
        if (is_array($vendorRelation)) {
            $vendor = $vendorRelation[0] ?? null;
        } elseif ($vendorRelation instanceof \Traversable && method_exists($vendorRelation, 'one')) {
            $vendor = $vendorRelation->one();
        } elseif (is_object($vendorRelation)) {
            $vendor = $vendorRelation;
        }

        if (!$vendor) {
            return false;
        }

        // Check if the farm belongs to this vendor
        $farm = \craft\elements\Entry::find()
            ->section('businesses')
            ->type('farm')
            ->id($farmId)
            ->relatedTo($vendor->id)
            ->one();

        return $farm !== null;
    }
}
