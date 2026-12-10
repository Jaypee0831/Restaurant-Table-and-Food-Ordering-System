# Reservation reminder schedule

`reservation_reminders.php` creates in-app notifications for the customer and active staff/admin users 15 minutes before a confirmed reservation. Run it once per minute so reminders are delivered close to the scheduled time.

On this XAMPP installation, create a Windows Task Scheduler task with:

- **Program/script:** `C:\xampp\php\php.exe`
- **Add arguments:** `"C:\xampp\htdocs\Restaurant Management & Table Reservation\cron\reservation_reminders.php"`
- **Trigger:** repeat every 1 minute, indefinitely

The provided `run_reservation_reminders.bat` can also be used as the task action. Notifications appear in the system's Notifications page.
