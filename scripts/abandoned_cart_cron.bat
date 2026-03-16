@echo off
REM Abandoned Cart Brevo Automation - Windows Batch Script
REM Run twice daily to process abandoned carts

REM Change to project directory
cd /d "C:\projects\Zabir\hacv2"

REM Run the abandoned cart automation
php craft custommodule/brevo/abandoned-cart --hours=2

REM Log the execution with timestamp
echo %date% %time% - Abandoned cart job executed >> storage\logs\abandoned_cart_cron.log

REM Show completion message
echo Abandoned cart cron job completed successfully!
