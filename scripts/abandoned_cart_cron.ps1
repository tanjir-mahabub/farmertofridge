# Abandoned Cart Brevo Automation - PowerShell Script
# Run twice daily to process abandoned carts

# Change to project directory
Set-Location "C:\projects\Zabir\hacv2"

# Run the abandoned cart automation
php craft custommodule/brevo/abandoned-cart --hours=2

# Log the execution with timestamp
$timestamp = Get-Date -Format "yyyy-MM-dd HH:mm:ss"
"$timestamp - Abandoned cart job executed" | Out-File -Append -FilePath "storage\logs\abandoned_cart_cron.log"

# Show completion message
Write-Host "Abandoned cart cron job completed successfully!" -ForegroundColor Green
