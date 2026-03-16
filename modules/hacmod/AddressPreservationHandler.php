<?php

namespace modules\hacmod;

use Craft;
use craft\base\Component;
use craft\commerce\elements\Order;
use craft\commerce\events\TransactionEvent;
use craft\commerce\services\Payments;
use modules\hacmod\CustomFunctions;

use yii\base\Event;

/**
 * Address Preservation Handler
 * 
 * Ensures addresses are preserved during the payment process,
 * preventing them from being deleted when an order is completed
 */
class AddressPreservationHandler extends Component
{
    // Use the constants from the behavior class for consistency
    const EVENT_AFTER_COMPLETE_ORDER = 'EVENT_AFTER_COMPLETE_ORDER';
    
    /**
     * Initialize the handler by registering event listeners
     */
    public function init(): void
    {
        parent::init();
        
      
    }
    
    /**
     * Handle after process payment event
     * 
     * @param TransactionEvent $event
     */
 
} 