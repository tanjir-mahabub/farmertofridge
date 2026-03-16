#!/bin/bash
# Abandoned Cart Brevo Automation - Cron Script
# Run twice daily to process abandoned carts

# Change to your project directory
cd /home/u3-vwupjnaztxlv/www/farmertofridge.com.au/public_html

# Run the abandoned cart automation
/usr/bin/php craft custommodule/brevo/abandoned-cart --hours=2

# Log the execution
echo "$(date '+%Y-%m-%d %H:%M:%S') - Abandoned cart job executed" >> storage/logs/abandoned_cart_cron.log


