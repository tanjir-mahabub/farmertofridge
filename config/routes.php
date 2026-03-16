<?php

/**
 * Site URL Rules
 *
 * You can define custom site URL rules here, which Craft will check in addition
 * to routes defined in Settings → Routes.
 *
 * Read all about Craft's routing behavior, here:
 * https://craftcms.com/docs/4.x/routing.html
 */

return [
    
    'commerce-stripe-payments/create-payment-intent' => 'hacmod/stripe/create-payment-intent',
    // WEBHOOK ORDER MGMT
    'actions/webhooks' => '/Users/nathanielpanares/hacl_online/hac_v2/hacv2/modules/hacmod/webhooks.php',

    'about' => ['template' => 'about/_entry.twig'],
    'delivery' => ['template' => 'delivery/_entry.twig'],
    'privacy-policy' => ['template' => 'privacy-policy.twig'],
    'terms-of-service' => ['template' => 'terms-of-service.twig'],
    'cookie-policy' => ['template' => 'cookie-policy.twig'],
    'faq' => ['template' => 'faq.twig'],
    'mission' => ['template' => 'mission.twig'],
    'contact' => ['template' => 'contact.twig'],
    
    // Contact form route
    'contact/submit' => 'hacmod/contact/submit',

    // Farm reviews
    'reviews/submit'       => 'hacmod/reviews/submit',
    'reviews/update'       => 'hacmod/reviews/update',
    'reviews/delete'       => 'hacmod/reviews/delete',
    'reviews/reply'        => 'hacmod/reviews/reply',
    'reviews/delete-reply' => 'hacmod/reviews/delete-reply',
    'reviews/farm-edit'    => 'hacmod/reviews/farm-edit',
    
    // Test email routes (for debugging)
    'test-email' => 'hacmod/test-email/index',
    'test-email/send' => 'hacmod/test-email/send',
    'test-email/order-confirmation' => 'hacmod/test-email/order-confirmation',
    'open/order-confirmation' => 'hacmod/test-email/open-order-confirmation',
    'open/farmer-order-confirmation' => 'hacmod/test-email/open-farmer-order-confirmation',


    // BLOGS

    // 'blog/<category>' => ['template' => 'customer-blog/_list.twig'],
    // 'blog' => ['template' => 'customer-blog/_list.twig'],
    
    // GUIDES (uses blog data from blog section)
    'guide' => ['template' => 'guide/index.twig'],
    'guide/<entrySlug:[^\/]+>' => ['template' => 'guide/_entry.twig'],
     
    
    //paypalcallback
   'shop/paypal/callback' => 'hacmod/orders/paypal-callback',

    //SHOP
    'shop' => ['template' => 'shop/products/index.twig'],
    'shop/products' => ['template' => 'shop/products/index.twig'],
    'shop/customer/orders' => ['template' => 'shop/customer/orders/index.twig'],
    'shop/customer/orders/<orderNumber>' => ['template' => 'shop/customer/orders/order.twig'],
    'shop/customer/orders/<orderNumber>/print' => ['template' => 'shop/customer/orders/print.twig'],
    'shop/customer/tickets' => 'hacmod/orders/ticket-customer',
    'shop/customer/tickets/details/<id:\d+>' => 'hacmod/orders/single-ticket-customer',    'shop/customer/ticket/new/<orderNumber>' => ['template' => 'shop/customer/ticket/new.twig'],
    'shop/shipping-methods' => 'hacmod/orders/shipping-methods',
    'shop/customer/orders/<orderNumber:[A-Za-z0-9\-]+>/invoice' => 'hacmod/orders/order-invoice',
    'adminv2/dashboard' => 'hacmod/orders/statedashboard',
    'adminv2/shop-page-management' => 'hacmod/shop-page/index',
    'adminv2/shop-page-management/save' => 'hacmod/shop-page/save',
    'adminv2/custom-fee' => 'hacmod/custom-fee/index',
    'adminv2/custom-fee/save' => 'hacmod/custom-fee/save',
    'adminv2/invoice-management' => 'hacmod/orders/invoiceindex',
    'adminv2/api-tools' => 'hacmod/orders/apitools',
    // Backward-compatible aliases
    'shop-page-manager' => 'hacmod/shop-page/index',
    'shop-page-manager/save' => 'hacmod/shop-page/save',
    //VENDOR BACKEND

    'v/' => ['template' => '_vendor/home'],
    'v/home' => ['template' => '_vendor/home'],

    'v/wizard' => ['template' => '_vendor/dashboard/setup_wizard/setup_wizard.twig'],
    'v/wizard/goto' => ['template' => '_vendor/dashboard/setup_wizard/_goto.twig'],
    'v/wizard/<page:.*>' => ['template' => '_vendor/dashboard/setup_wizard/setup_wizard.twig'],

    'v/settings' => ['template' => '_vendor/settings'],

    // SHIPPING
    'v/shipping/' => ['template' => '_vendor/shipping/_global.twig'],
    'v/shipping/<tab>' => ['template' => '_vendor/shipping/_global.twig'],
    'v/shipping/<tab:zones>/<zoneId>' => ['template' => '_vendor/shipping/_global.twig'],
    'v/shipping/<tab:pickups>/<zoneId>' => ['template' => '_vendor/shipping/_global.twig'],
    'v/shipping/<tab:methods>/<methodId:new>/<methodType>' => ['template' => '_vendor/shipping/_global.twig'],
    'v/shipping/<tab:methods>/<methodId>' => ['template' => '_vendor/shipping/_global.twig'],

    //Deliveries
    //      'v/deliveries/sync-becool' =>   'hacmod/orders/find-be-cool',
     'v/farms/<id:\d+>/deliveries' => 'hacmod/orders/find-be-cool',
     
     //Tickets
     'v/farms/<id:\d+>/tickets' => 'hacmod/orders/ticket-farmer',
      'v/farms/<id:\d+>/ticket-details' => 'hacmod/orders/ticket-farmer-detail',
      'v/farms/<id:\d+>/order-details/<orderId:\d+>' => 'hacmod/orders/order-details',
     //Line-Haul&Delivery
     'v/farms/<id:\d+>/line-haul-and-delivery' => 'hacmod/orders/line-haul-and-delivery',
     'v/farms/<id:\d+>/linehaul/zone-toggle' => 'custommodule/api/zone-toggle',
     'v/farms/<id:\d+>/linehaul/zone-toggle-bulk' => 'custommodule/api/zone-toggle-bulk',
     'v/farms/<id:\d+>/linehaul/zone/<zoneId:\d+>/locations' => 'hacmod/orders/zone-locations',
     'v/farms/<id:\d+>/linehaul/zone/<zoneId:\d+>/save' => 'hacmod/orders/zone-save',
         
     
     'v/farms/<id:\d+>/coupons' => 'hacmod/orders/coupons',
      'v/farms/<farmId:\d+>/coupons/new' => ['template' => '_vendor/coupon/create'],
      'v/farms/<farmId:\d+>/coupons/<couponId:\d+>/edit' => 'hacmod/orders/edit-coupon',
      
      //Group Addons
       'v/farms/<id:\d+>/group-addons' => 'hacmod/orders/group-addons',  
       'v/farms/group-addons-update/<id:\d+>' => 'hacmod/orders/group-addons-update',
       'v/farms/<id:\d+>/group-addons-create/<productId:\d+>' => 'hacmod/orders/group-addons-create',  
       'v/farms/group-addons/save' => 'hacmod/orders/group-addons-save',
       'v/farms/group-addons-delete/<id:\d+>' => 'hacmod/orders/group-addons-delete',

      // Azurpay
      'pay/create'   => 'hacmod/orders/create',
      'pay/callback' => 'custommodule/api/callback',
      'pay/status'   => 'hacmod/orders/status',


    'getting-started-with-farmer-to-fridge' => ['template' => 'guide/index.twig'],

 

       //  '/deliveries/search' => 'hacmod/deliveries/filter-becool',
    // ORDERS
    'v/orders' => 'hacmod/orders/orders',
    'v/orders/my-run' => ['template' => '_vendor/orders/_order_list.twig'],
    'api/unallocated-orders' => 'hacmod/orders/get-unallocated-orders-as-json',
    'api/run-orders' => 'hacmod/orders/get-run-orders-as-json',
    'api/search-order-runs' => 'hacmod/orders/search-order-runs',
    'v/orders/status' => ['template' => '_vendor/orders/_order_status.twig'],
    'v/orders/new' => ['template' => '_vendor/orders/_create_run.twig'],
    'v/orders/order-list' => ['template' => '_vendor/orders/_current_runs.twig'],
    'v/orders/order-details/<orderId:\d+>' => ['template' => '_vendor/orders/_order_details.twig'],
    'v/orders/current-run' => ['template' => '_vendor/orders/_order_runs.twig'],
    'v/orders/order-message-run' => ['template' => '_vendor/orders/_order_message_list.twig'],
    'v/orders/manage' => ['template' => '_vendor/orders/_order_manage.twig'],
    'v/orders/split' => ['template' => '_vendor/orders/_split_run.twig'],
    'v/orders/closed' => ['template' => '_vendor/orders/_closed_runs.twig'],
    'v/orders/delivery-details/<orderId:\d+>' => ['template' => '_vendor/orders/_delivery_details.twig'],
    'v/orders/archive' => ['template' => '_vendor/orders/_archived_list.twig'],
    'v/orders/export/<id:\d+>' => '_vendor/orders/_export.twig',
    'v/orders/save-tracking-codes' => 'hacmod/orders/save-tracking-codes',
     'v/orders/delivery-pod' => 'hacmod/orders/pod',


    'v/orders/admin/allorders' => ['template' => '_vendor/orders/_allcustomer_orders.twig'],
    'v/orders/admin/importcsv' => ['template' => '_vendor/orders/_importcsv_data.twig'],
    'v/orders/admin/allmessages' => ['template' => '_vendor/orders/_allcustomer_messages.twig'],
    'v/orders/admin/allvendors' => ['template' => '_vendor/orders/_allvendors.twig'],
    'v/orders/admin/allcustomers' => ['template' => '_vendor/orders/_allcustomers.twig'],
    'v/orders/admin/alltickets' => ['template' => '_vendor/orders/_ticketsall.twig'],
    'v/orders/tickets' => ['template' => '_vendor/orders/_tickets.twig'],
  

    'v/orders/unallocatedorders' => 'hacmod/orders/saveorderruns',
    'v/orders/vendororderrun' => 'hacmod/orders/savevendorrunslect',
    'v/orders/viewrun' => 'hacmod/orders/viewruns',
    
    //'v/orders/messageorderrun' => 'hacmod/orders/savemessageorderruns',
    'v/orders/messageorderrun' => 'hacmod/orders/sendmessageorderruns',
    'v/orders/updateorderrun' => 'hacmod/orders/updateorderruns',
    'v/orders/mark-run-delivered' => 'hacmod/orders/mark-run-delivered',
    'v/orders/archive-run' => 'hacmod/orders/archive-run',
    'v/orders/mark-paid' => 'custommodule/api/mark-order-paid',
    'v/orders/backfill-orderlists' => 'custommodule/api/backfill-order-list',
    'v/orders/sendmail' => 'hacmod/orders/sendtestmail',
    'v/orders/removeorderrun' => 'hacmod/orders/removerunslect',
    'v/orders/custorder' => 'hacmod/orders/getcustomerorder',
    'v/orders/updorder' => 'hacmod/orders/updatecustorder',
    'v/orders/sendmsg' => 'hacmod/orders/sendmessageorder',

    'v/orders/exportcsv' => 'hacmod/orders/exportordercsv',
    'v/orders/exportitemcsv' => 'hacmod/orders/exportitemcsv',
    'v/orders/exportcsvpacking' => 'hacmod/orders/exportpacking',
    'v/orders/exportcsvsheet' => 'hacmod/orders/exportpackingsheet',
    'v/orders/exportcsvpersheet' => 'hacmod/orders/exportpackingpersheet',
    'v/orders/ticket' => 'hacmod/orders/sendticket',
    'v/orders/msgticket' => 'hacmod/orders/sendticketmsg',

    'v/orders/getticket' => 'hacmod/orders/getmsgticket',
    'v/orders/ticket/<token>/' => ['template' => '_vendor/orders/_ticketmsg.twig'],
    'v/orders/chkticket' => 'hacmod/orders/ticketorder',
    'v/orders/closeticket' => 'hacmod/orders/closeticket',
    'v/orders/new/ticket/<token>/' => ['template' => '_vendor/orders/_ticketnewmsg.twig'],
    'v/orders/v2/orders' => ['template' => '_vendor/orders/_v2orderlist.twig'],
  
    'v/orders/v2/productorders' => ['template' => '_vendor/orders/_v2productorders.twig'],
    'v/orders/payout-reports' => 'hacmod/vendor-payout/index',
    'v/orders/payout-reports/request' => 'hacmod/vendor-payout/request',
    'v/orders/payout-reports/download/<id:\d+>' => 'hacmod/vendor-payout/download',
    'v/exportcsv' => 'hacmod/orders/exportcsv',
  
    //'v/orders/exportcsv-manifest' => 'hacmod/orders/exportmanifestcsv',
    'v/importdata' => 'hacmod/orders/saveallcsvdata',

    'v/updateimportdata' => 'hacmod/orders/updatecsvdata',
    'v/updateimportmetadata' => 'hacmod/orders/updatecsvdatameta',

    //viewing of email templates
    'v/view/template1' => ['template' => '_email/order_update.twig'],
    'v/view/template2' => ['template' => '_email/send_order_message.twig'],
    // 'v/view/template3' => ['template' => '_email/order_message_runs.twig'],

    'v/viewpdf' => ['template' => 'fpdf186/createpdf.php'],

    // Runs
    'v/runs/list' => ['template' => '_vendor/orders/_order_runs_list.twig'],
    'v/runs/export' => 'orders/default/export-csv',

    // PRODUCTS
    'v/products/' => ['template' => '_vendor/products/_global.twig'],
    'v/products/<productId:new>/' => ['template' => '_vendor/products/_global.twig'],
    'v/products/<productId:new>/<ownerId>/<pType>/<pCat>' => ['template' => '_vendor/products/_global.twig'],
    'v/products/<productId:\d+>' => ['template' => '_vendor/products/_global.twig'],
    'v/products/<productId:\d+>/<tab>' => ['template' => '_vendor/products/_global.twig'],

    'v/tst/' => ['template' => '_vendor/_test.twig'],

    // FARMS (Public)
    'farms/<farmSlug:[^\/]+>' => ['template' => 'farms/_entry.twig'],
    'farms' => ['template' => 'farms/index.twig'],
    
    // FARMS (Admin)
    'farms/<farmId:\d+>/sz/<zoneId:\d+>' => ['template' => 'farm/_delivery-map'],
    'v/farms' => ['template' => '_vendor/farms'],
    'v/farms/<farmId:new>' => ['template' => '_vendor/farms/farm'],
    'v/farms/<farmId:\d+>/<page:settings>/<tab>' => ['template' => '_vendor/farms/farm'],
    'v/farms/<farmId:\d+>/<page:\w+>' => ['template' => '_vendor/farms/farm'],
    'v/farms/<farmId:\d+>' => ['template' => '_vendor/farms/farm'],

    //complete order
    'v/complete-order' => 'hacmod/orders/completeorder',
    //payment schedules
    'v/payment-schedules' => 'hacmod/orders/paymentschedules',
    //summary/totals
    'v/summary-totals' => 'hacmod/orders/summarytotals',
    //monthly sales
    'v/monthly-sales' => 'hacmod/orders/monthlysales',
    //coupons
    // BUTCHERS

    'v/butchers' => ['template' => '_vendor/butchers'],

    // butcher settings
    'v/butchers/<butcherId:new>' => ['template' => '_vendor/butchers/butcher'],
    'v/butchers/<butcherId:\d+>/<page:settings>/<tab>' => ['template' => '_vendor/butchers/butcher'],

    // butchers individual cutsheet pages
    'v/butchers/<butcherId:\d+>/<page:cutsheets>/<cutsheetId:\d+>/<tab>' => ['template' => '_vendor/butchers/butcher'],
    'v/butchers/<butcherId:\d+>/<page:cutsheets>/<cutsheetId:new>/<cutsheetType>/<animal>' => ['template' => '_vendor/butchers/butcher'],
    'v/butchers/<butcherId:\d+>/<page:cutsheets>/<cutsheetId:new>' => ['template' => '_vendor/butchers/butcher'],

    // catch all other butcher urls
    'v/butchers/<butcherId:\d+>/<page:.*>' => ['template' => '_vendor/butchers/butcher'],
    'v/butchers/<butcherId:\d+>' => ['template' => '_vendor/butchers/butcher'],

    // Endpoints for App (DO NOT REMOVE!!)
    'api' => 'graphql/api',
    'actions/custommodule/api/register' => 'custommodule/api/register',
    'actions/custommodule/api/verifyEmail' => 'custommodule/api/verify-email',
    'actions/custommodule/api/resendVerification' => 'custommodule/api/resend-verification',
    'actions/custommodule/api/track' => 'custommodule/api/tracking-by-email',
    'actions/custommodule/api/order' => 'custommodule/api/active-order-by-email',   
    'actions/custommodule/api/pod' => 'custommodule/api/pod',  
    'actions/custommodule/api/handle-delivery-webhook' => 'custommodule/api/handle-delivery-webhook',
    'api/get-unread-notification/<userId:\d+>' => 'custommodule/api/get-unread-notification',   
    'api/mark-notifications-read' => 'custommodule/api/mark-notifications-read',
    'api/save-push-token' => 'custommodule/api/save-push-token',
    'api/delivery-receive-issue' => 'custommodule/api/delivery-receive-issue',
    'api/get-mobile-app-banners' => 'custommodule/api/get-mobile-app-banners',
    'api/user/default-address' => 'custommodule/api/set-default-address',
    'api/delete-address' => 'custommodule/api/delete-address',
    'api/save-address' => 'custommodule/api/save-address',
    'api/get-address' => 'custommodule/api/get-address',
    // 'api/find-be-cool' => 'custommodule/api/find-be-cool',
    'api/user/received-confirm' => 'custommodule/api/received-confirmation',
    'api/ticket/create' => 'custommodule/api/create-ticket',
    'api/tickets/<userId:\d+>' => 'custommodule/api/get-tickets-by-user',
    'api/tickets/message' => 'custommodule/api/send-ticket-message',
    'api/tickets/get-message' => 'custommodule/api/get-ticket-messages',
    'becool/webhook/create' => 'custommodule/api/create-becool-webhook',
    'api/tracking/start' => 'custommodule/api/start-tracking-job',
    'api/product/<farmId:\d+>' => 'custommodule/api/farmer-product',
    'api/group-add-ons/<farmId:\d+>' => 'custommodule/api/group-add-ons',
    'api/tickets/status' => 'custommodule/api/ticket-status',
    'api/shipping/ticket' => 'custommodule/api/shipping-method',
    'api/shipping/quote'=> 'custommodule/api/shipping-quote',
  
  ];
