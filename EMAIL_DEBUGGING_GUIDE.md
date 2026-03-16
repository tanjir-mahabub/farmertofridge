# Email Not Received - Debugging Guide

## Issues Fixed

### ✅ 1. Hardcoded Email Address
**Fixed:** Changed `'email_id' => "zabirstackifya@gmail.com"` to `'email_id' => $email`

### ✅ 2. Missing Order Details
**Fixed:** Uncommented `LAST_ORDER_NUMBER` and `LAST_ORDER_TOTAL` in contact properties

### ✅ 3. Enhanced Logging
**Added:** Comprehensive logging for every step of the email sending process

---

## Step-by-Step Debugging

### Step 1: Check the Logs

After making a test purchase, check the logs:

```powershell
# Windows PowerShell
Get-Content storage\logs\web-2025-12-04.log -Tail 200 | Select-String "BREVO|EMAIL|CUSTOMER"
```

### Step 2: What to Look For in Logs

#### ✅ **SUCCESS Pattern:**
```
[BREVO_AUTOMATION] ========== START BREVO AUTOMATION ==========
[BREVO_AUTOMATION] Order ID: 123 | Order Number: 100001 | Email: customer@example.com
[BREVO_AUTOMATION] Customer data: FirstName=John | LastName=Doe | Phone=+123456
[BREVO_AUTOMATION] 📤 Sending data to Brevo...
[BREVO_EVENT_FORMAT] ✅ Event sent successfully
[BREVO_AUTOMATION] ✅ Event data sent successfully to Brevo
[CUSTOMER_EMAIL] 📧 Preparing customer email for: customer@example.com
[CUSTOMER_EMAIL] ✅ Email template rendered successfully
[CUSTOMER_EMAIL] 📤 Sending email via Brevo to: customer@example.com
[BREVO] Sending email to: [{"email":"customer@example.com"}]
[BREVO] ✅ Email sent successfully
[CUSTOMER_EMAIL] ✅ Email sent successfully to: customer@example.com
```

#### ❌ **ERROR Patterns to Watch For:**

**1. API Key Error:**
```
[BREVO] ❌ Email failed: Unauthorized | Code: 401
```
**Solution:** Check your Brevo API key in `modules/brevo/Module.php` line 17

**2. Invalid Email Format:**
```
[BREVO_EVENT_FORMAT] ❌ Failed: Invalid email format
```
**Solution:** Verify customer email is valid

**3. Template Rendering Error:**
```
[CUSTOMER_EMAIL] ❌ Failed to send customer email via Brevo: Unable to find template
```
**Solution:** Check if `templates/_email/orderConfirmation.twig` exists

**4. Network/API Error:**
```
[BREVO] ❌ Email failed: Connection timeout
```
**Solution:** Check internet connection and Brevo API status

---

## Step 3: Verify Brevo Configuration

### Check API Key

1. Open `modules/brevo/Module.php`
2. Line 17: Verify your API key is correct
```php
private const API_KEY = 'xkeysib-XXXXX...';
```

3. Test your API key:
   - Log in to https://app.brevo.com
   - Go to **Settings** > **SMTP & API**
   - Copy the API key and compare

### Check Brevo Account

1. **Log in to Brevo Dashboard:** https://app.brevo.com
2. **Check Email Logs:** 
   - Go to **Transactional** > **Email Logs**
   - Look for emails sent to your test email
   - Check status (Sent, Delivered, Bounced, etc.)

3. **Check Sender Email:**
   - In `modules/brevo/Module.php` line 50:
   ```php
   'sender' => ['email' => 'zabirraihan570@gmail.com', 'name' => 'Farmer to Fridge']
   ```
   - Make sure this sender email is **verified** in Brevo
   - Go to **Settings** > **Senders & IP** in Brevo to verify

4. **Check Account Limits:**
   - Free accounts have daily email limits
   - Go to **Account** > **My Plan** to check usage

---

## Step 4: Test Purchase Flow

### Make a Test Order:

1. **Use a valid email address** you can access
2. Complete the checkout process
3. Immediately check the logs:

```powershell
# Live log monitoring
Get-Content storage\logs\web-2025-12-04.log -Wait -Tail 100
```

### Expected Log Flow:

```
[AFTER_COMPLETE] Registering handler1
[AFTER_COMPLETE] Fired for order id=X number=Y email=test@example.com
[AFTER_COMPLETE] ✅ Allocated sequential number=100001
[AFTER_COMPLETE] Line items count: 2
[BREVO] 🚀 Triggering Brevo automation for test@example.com
[BREVO_AUTOMATION] ========== START BREVO AUTOMATION ==========
[BREVO_AUTOMATION] 📤 Sending data to Brevo...
[BREVO_EVENT_FORMAT] ✅ Event sent successfully
[EMAIL] 📧 Sending customer email via Brevo...
[CUSTOMER_EMAIL] ✅ Email sent successfully
[EMAIL] ✅ Customer email sent successfully
[AFTER_COMPLETE] ========== ORDER COMPLETION HANDLER FINISHED ==========
```

---

## Step 5: Common Issues & Solutions

### Issue 1: "Email sent successfully" in logs but not received

**Possible Causes:**
1. Email in spam folder
2. Brevo sender not verified
3. Recipient email blocks transactional emails

**Solutions:**
- Check spam/junk folder
- Verify sender email in Brevo dashboard
- Use a different test email (Gmail, Outlook)

### Issue 2: "Unauthorized" error (401)

**Cause:** Invalid or expired API key

**Solution:**
1. Get new API key from Brevo dashboard
2. Update `modules/brevo/Module.php` line 17
3. Run `composer dump-autoload`
4. Clear Craft cache: `php craft clear-caches/all`

### Issue 3: Template rendering error

**Cause:** Email template file missing or has errors

**Solution:**
1. Check if file exists: `templates/_email/orderConfirmation.twig`
2. Check for syntax errors in the template
3. Test template rendering separately

### Issue 4: Email shows as "Sent" in Brevo but bounced

**Cause:** Invalid recipient email or email server rejected

**Solution:**
- Check Brevo logs for bounce reason
- Verify recipient email is valid and active
- Check recipient email server isn't blocking

---

## Step 6: Quick Test Commands

### Clear cache and test:
```powershell
php craft clear-caches/all
```

### Check recent errors only:
```powershell
Get-Content storage\logs\web-2025-12-04.log | Select-String "❌" | Select-Object -Last 20
```

### Check successful emails:
```powershell
Get-Content storage\logs\web-2025-12-04.log | Select-String "✅ Email sent successfully"
```

### Search for specific email:
```powershell
Get-Content storage\logs\web-2025-12-04.log | Select-String "customer@example.com"
```

---

## Step 7: What Data is Being Sent

The system now sends data in this exact format to Brevo:

```json
{
  "event_name": "order_completed",
  "identifiers": {
    "email_id": "customer@example.com"
  },
  "contact_properties": {
    "FIRSTNAME": "John",
    "LASTNAME": "Doe",
    "PHONE": "+1234567890",
    "LAST_ORDER_NUMBER": "100001",
    "LAST_ORDER_TOTAL": 150.50
  }
}
```

Plus, a separate transactional email is sent with the order confirmation.

---

## Need More Help?

### Share your log output:

After making a test purchase, run:

```powershell
Get-Content storage\logs\web-2025-12-04.log -Tail 200 | Select-String "BREVO|EMAIL|CUSTOMER|❌" | Out-File debug_output.txt
```

Then share the `debug_output.txt` file for analysis.

### Check These Files:

1. `modules/brevo/Module.php` - Brevo configuration
2. `modules/hacmod/Module.php` - Order completion handler
3. `templates/_email/orderConfirmation.twig` - Email template
4. `storage/logs/web-2025-12-04.log` - Application logs

---

## Status Checklist

Before troubleshooting, verify:

- [ ] Brevo API key is correct and active
- [ ] Sender email (zabirraihan570@gmail.com) is verified in Brevo
- [ ] Email template exists at `templates/_email/orderConfirmation.twig`
- [ ] Test with a valid, accessible email address
- [ ] Check spam folder
- [ ] Brevo account has available email credits
- [ ] No errors in `storage/logs/web-2025-12-04.log`

---

**Last Updated:** December 4, 2025

