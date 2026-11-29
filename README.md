# Technician Management System with Live Tracking

A database-backed academic project for managing local service technicians, customer bookings, job status updates, reviews, and live location sharing. The sample service areas and coordinates are based around Kathmandu Valley.

## Features

- Separate customer, technician, and administrator roles.
- New customers and technicians submit one identity/qualification document for private administrator review; pending users may sign in, but new bookings and technician job features require approval.
- Technician search and recommendations using service match, distance from a selected area or optional current location, rating, experience, and availability.
- Customer booking, booking history, pending-booking cancellation, and profile management.
- Technician approval, availability, job workflow, profile, and completed-job history.
- Browser geolocation sharing and a simulation mode for demonstrations without GPS.
- Customer and technician tracking maps with street/satellite layers, satellite place-name labels, a location trail, OpenStreetMap road directions, distance and approximate ETA, status timeline, accuracy, and stale-location indicator.
- Administrator live map with street/satellite layers, satellite place-name labels, and availability, busy, and stale location markers.
- Database notifications with an unread badge and mark-as-read controls.
- Customer complaints linked to eligible bookings, administrator notifications, complaint review, and auditable technician assignment restrictions.
- Booking charge notice for the Rs. 300 home visit fee, plus technician-entered completion and charge notes visible to customers.
- One review per completed booking; technician average ratings are recalculated when reviews are submitted or removed.
- Administrator dashboard and charts, customer/technician controls, administrator profile editing, category management, booking search, review moderation, reports, technician/customer performance rankings, and live map.
- Prepared PDO queries, password hashing, session role checks, CSRF protection for POST actions, server-side validation, and safe profile-image checks.

## Technology

- PHP 8+ without a framework or Composer
- MySQL 8+ with PDO
- HTML, CSS, vanilla JavaScript, and Bootstrap 5 via CDN
- Chart.js via CDN
- Leaflet.js, OpenStreetMap street/routing data, and Esri satellite imagery/place-name labels via public services
- XAMPP on Windows

The application uses polling rather than WebSockets. The technician location API is polled/sent at intervals, customer tracking polls every 5 seconds, the administrator map refreshes every 10 seconds, and notification badges refresh every 60 seconds.

## Requirements

- XAMPP with Apache, PHP 8+, MySQL 8+, and the PHP PDO MySQL driver enabled.
- PHP `fileinfo` enabled for profile-image and private identity-document MIME validation.
- PHP `upload_max_filesize` set to at least `5M` and `post_max_size` to at least `6M` for identity-document uploads.
- An internet connection for Bootstrap, Chart.js, Leaflet, map tiles, satellite imagery, and road directions.
- The project folder at `C:\xampp\htdocs\technician_tracking`.

## Installation

1. Copy the project into `C:\xampp\htdocs\technician_tracking`.
2. Open the XAMPP Control Panel and start **Apache** and **MySQL**.
3. Open `http://localhost/phpmyadmin/`.
4. Sign in with the local XAMPP MySQL account. The default configuration expects host `127.0.0.1`, database user `root`, and an empty password.
5. From phpMyAdmin's server view, choose **Import**, select [database/database.sql](./database/database.sql), and run the import. The SQL creates the `technician_tracking` database and its tables and sample data.

   **Warning:** `database/database.sql` drops and recreates the application tables. Reimporting it destroys data in those tables. Use it for a fresh installation or after backing up data; do not reimport it just to apply an update.

6. Confirm the settings in [config/database.php](./config/database.php). The defaults are:

   - Host: `127.0.0.1`
   - Database: `technician_tracking`
   - User: `root`
   - Password: empty
   - Time zone: `Asia/Kathmandu`

7. Ensure the `uploads` directory exists and is writable by Apache if profile-image uploads are to be tested. The application allows JPEG, PNG, and WebP files up to 2 MB and checks the image data as well as its MIME type.
8. Identity documents are saved outside the public web directory in `C:\xampp\technician_tracking_private`. Apache must be able to create and write to this directory. Uploads accept PDF, JPEG, or PNG files up to 5 MB.
9. Visit `http://localhost/technician_tracking/`. The demo login hashes are initialized with PHP `password_hash()` when the homepage, login page, or database connection test is first opened.

The project base URL is `/technician_tracking`, configured by `APP_BASE_URL` in [includes/functions.php](./includes/functions.php). If you use another folder name, update that constant.

### Existing Stage 1 database

The main SQL file already defines the Stage 6 microsecond-precision location timestamp. If you imported an earlier version of the schema before Stage 6, select the existing `technician_tracking` database in phpMyAdmin and import [database/upgrade_stage6_tracking.sql](./database/upgrade_stage6_tracking.sql) once. Do not import the full schema to apply this migration.

### Existing database: complaints and technician restrictions

The current full schema includes customer complaints and technician assignment restrictions. If you already have project data, select `technician_tracking` in phpMyAdmin and import [database/upgrade_complaints.sql](./database/upgrade_complaints.sql) once. This migration adds the restriction flag and complaint/audit tables without deleting bookings or accounts. Do not reimport the full schema to apply it.

### Existing database: service charge notes

If you already have project data, select `technician_tracking` in phpMyAdmin and import [database/upgrade_service_charge_notes.sql](./database/upgrade_service_charge_notes.sql) once. This adds a nullable completion-note column to bookings without changing existing records. Do not reimport the full schema.

### Existing database: identity verification

If you already have project data, select `technician_tracking` in phpMyAdmin and import [database/upgrade_identity_verification.sql](./database/upgrade_identity_verification.sql) once. This adds the private document-review table without changing existing accounts or bookings. New registrations require a document; accounts with no verification record are treated as existing accounts and are not blocked. Do not reimport the full schema to apply this migration.

### Connection check

Open `http://localhost/technician_tracking/database/test_connection.php`. A successful page reports the connected database and number of tables.

## Demo logins

| Role | Email | Password |
| --- | --- | --- |
| Administrator | `admin@demo.com` | `Admin@123` |
| Customer | `customer@demo.com` | `Customer@123` |
| Technician | `tech@demo.com` | `Tech@123` |

These are local demonstration credentials. Change them and secure MySQL before deploying the application anywhere beyond a local classroom/demo environment.

On a fresh database import, booking **#1** is a pending Computer Repair request from the demo customer assigned to the demo technician. It includes customer coordinates for the tracking demonstration. If the database has already been used, its status may have changed; choose another suitable booking or create a new one.

## Suggested demo walkthrough

1. Sign in as `tech@demo.com` and open **My Jobs**. Open booking #1 and accept it.
2. Set the job to **On the way**. On the job details page, choose **Start simulation mode**. The simulation sends 20 clearly simulated positions over about 50 seconds; it is not GPS.
3. In a separate browser or private window, sign in as `customer@demo.com`. Open **My Bookings** and choose **Track technician** for that booking.
4. Observe the technician marker, trail, road route and written directions, device-reported accuracy (when present), last-update age, distance, approximate ETA, status timeline, and notification badge. Use the map layer control to switch between street imagery and satellite imagery with place-name labels.
5. Return to the technician session and set the job to **In progress**. Location sharing stops at this transition. Before marking the job **Completed**, enter a short note confirming the visit charge and recording any additional time or materials.
6. As the customer, open the completed booking and submit a 1-5 star review with an optional comment. The technician's average rating is recalculated.
7. Sign in as `admin@demo.com`. Explore the dashboard and charts, technician/customer controls, categories, booking search, review moderation, reports, technician and customer performance rankings, and the street/satellite live map with place-name labels.

## Role workflows

- **Customer:** search technicians, submit a booking, cancel only while it is pending, follow an eligible booking, report one issue per accepted booking, and review a completed booking once.
- **Customer:** submit one PDF/JPEG/PNG identity or qualification document at registration. Sign in while it is pending; booking is enabled after an administrator approves it. If rejected, the customer can see the reason and replace the document from **Verification**.
- **Customer:** review the fixed Rs. 300 visit charge before booking; materials used and service time beyond one hour may cost extra. Any extra charges should be confirmed with the technician before work starts.
- **Technician:** complete a profile and choose services, wait for administrator approval, then accept/reject requests and move accepted jobs through On the way, In Progress, and Completed. A restriction prevents new assignments but does not disable login or interrupt active jobs.
- **Technician:** submit one PDF/JPEG/PNG identity or qualification document at registration. Both document verification and technician application approval are required before job features are available. Rejected documents can be replaced from **Verification**.
- **Technician:** enter a brief free-text completion and charge note before marking a job complete. The saved note appears in the customer's booking history.
- **Administrator:** review private customer and technician identity documents, approve or reject with a reason, and download documents through the admin-only review queue. Technician application approval remains a separate decision.
- **Administrator:** edit your account details by selecting your name in the navbar; approve/reject technicians, block/unblock customer and technician accounts, review complaints and manually restrict or restore technician assignments, manage service categories, review bookings, remove reviews, inspect reports and technician/customer performance rankings, and view technician locations.

Technician acceptance changes availability to unavailable; completing an unrestricted job makes the technician available again. A restriction remains in force after an active job finishes, and the technician must explicitly opt back into availability after an administrator lifts it. Complaints do not automatically restrict an account; administrators review the evidence and decide manually. Administrators cannot reject or block a technician who has an active job, avoiding an interrupted job workflow.

## Manual test checklist

Use the checklist after installing the database. Some state-changing checks are easiest with a fresh import or newly created test accounts/bookings.

### Setup and authentication

- [ ] `database/test_connection.php` connects and reports the expected tables.
- [ ] Each demo account signs in and reaches the matching role dashboard.
- [ ] Sign out and sign back in; a blocked account is denied access.
- [ ] A new technician account remains pending until approved by an administrator.
- [ ] Register a customer and technician with one PDF/JPEG/PNG document; confirm both can sign in while document review is pending.
- [ ] Confirm a pending/rejected customer cannot submit a booking, including by directly posting to the server; approving the document enables booking.
- [ ] Confirm a pending/rejected technician cannot access job actions or share location; document approval alone does not approve the technician application.
- [ ] Reject a document with a reason; confirm the user can see the reason and resubmit a valid replacement.
- [ ] Confirm unsupported, invalid, oversized, and missing document uploads are rejected, and uploaded files are stored outside the public web directory.
- [ ] Confirm a technician cannot be approved from **Technicians** until their identity document is approved.
- [ ] A non-admin account cannot open administrator pages or the administrator location API.

### Customer bookings

- [ ] Search by category and selected area; technician cards show ratings, distance, and match details.
- [ ] Choose **Use my current location**, grant location permission, and confirm recommendations use the current position; deny permission and confirm manual area search remains available.
- [ ] Submit a valid booking and confirm it appears as Pending for both customer and assigned technician.
- [ ] Before submitting a booking, confirm the Rs. 300 visit charge and possible time/material charges are shown before technician confirmation.
- [ ] Submit invalid or incomplete booking data and confirm the server rejects it.
- [ ] Cancel a pending booking; confirm a non-pending booking cannot be cancelled by the customer.
- [ ] Check that a different customer cannot view or track another customer's booking.
- [ ] Submit a complaint for an accepted, on-the-way, in-progress, or completed booking; confirm a second complaint for the same booking is refused.
- [ ] Confirm a customer cannot report an issue for another customer's booking or a booking not yet accepted.

### Technician workflow and tracking

- [ ] Accept a pending booking and confirm the technician becomes unavailable.
- [ ] Reject a separate pending booking and confirm its status cannot be advanced.
- [ ] Move an accepted booking to On the way, then In progress, then Completed; reject invalid transitions.
- [ ] Try completing a job without a completion note; confirm it is rejected. Enter a free-text note and complete it; confirm the customer can read the saved note in My Bookings.
- [ ] Start simulation mode and confirm the map position/trail updates. Simulation positions must not claim GPS accuracy.
- [ ] Switch between street and satellite map layers; confirm road guidance appears when the technician is On the way and reports a useful fallback if routing is unavailable.
- [ ] If available, grant browser location permission and confirm device-reported accuracy is labeled as such.
- [ ] Deny location permission or disable browser geolocation; confirm the page reports the error and simulation remains available.
- [ ] Stop updates and wait more than 60 seconds; confirm the location is marked stale/offline.
- [ ] Confirm tracking writes are rejected once the job is no longer On the way.

### Notifications and reviews

- [ ] Confirm a new booking notifies the assigned technician.
- [ ] Confirm acceptance, rejection, On the way, In progress, completion, cancellation, and review submission create relevant notifications.
- [ ] Confirm complaint submission creates an unread notification for active admins and opens the correct complaint from that notification.
- [ ] Open an unread notification and confirm it becomes read; test **Mark all read**.
- [ ] Submit a review only for a completed booking owned by the signed-in customer.
- [ ] Confirm ratings outside 1-5 and duplicate reviews are rejected.
- [ ] Confirm technician average rating changes after a review is submitted and recalculates after an administrator removes a review.

### Administration

- [ ] Dashboard cards and charts show values from the database, including category, status, and monthly bookings.
- [ ] Select the administrator name in the navbar, update the profile, and confirm the new name appears in the navbar.
- [ ] Open **Performance rankings** and confirm technician ratings, completed jobs, and customer completed services are ranked from most to fewest using database records.
- [ ] Switch the administrator live map between street and satellite imagery and confirm technician markers retain their availability/busy/stale colors.
- [ ] Approve and reject a pending technician; confirm the technician receives the update.
- [ ] Review customer and technician identity documents in **Identity verification**; confirm approval/rejection notifications and the technician application remains a separate decision.
- [ ] Review a customer complaint, add a customer-visible response, and restrict new assignments; confirm the technician can still log in and update active jobs but cannot be selected, become available, or accept a pending request.
- [ ] Complete an active job while its technician is restricted; confirm the restriction persists. Lift it as an admin and confirm the technician must manually set availability before receiving new requests.
- [ ] Block and unblock a customer and technician. Confirm blocking an active-job technician is prevented.
- [ ] Add, edit, deactivate, and reactivate a category; confirm existing bookings remain intact.
- [ ] Search/filter bookings and open reports.
- [ ] Open the live map while a technician is sharing; confirm refresh occurs every 10 seconds and markers distinguish available, busy, unavailable, and stale locations.

### Validation and security

- [ ] Submit a POST form without a valid CSRF token and confirm it is rejected.
- [ ] Confirm forms/API actions cannot change another user's booking or notification.
- [ ] Try a non-image, unsupported image type, and oversized profile photo; confirm each is rejected.
- [ ] Confirm all displayed user-provided names, comments, and addresses render as text rather than HTML.

## Live tracking behavior and limitations

- Browser geolocation is optional and requires permission. Browsers generally require a secure context; `localhost` is allowed for local development.
- Device location updates are sent about every 5 seconds; the API rate-limits writes to one every 2 seconds. Simulation mode interpolates 20 positions at 2.5-second intervals for a demonstration. It is not a GPS fix and does not model real roads or traffic.
- The technician shares location only while the booking is **On the way**. Sharing stops when the job moves to **In progress**. Keep the technician page open during the demonstration; background browser throttling may delay updates.
- Customer coordinates are optional. Without customer coordinates, the app cannot display the customer marker or calculate distance/ETA, and simulation cannot run.
- Straight-line distance uses Haversine distance; its ETA is approximate and assumes 25 km/h. Road distance and written driving directions use the public OSRM service with OpenStreetMap road data; its time estimate is approximate and has no live traffic. Route requests send the technician and customer coordinates to that third-party service. Routing refreshes after the technician moves at least 100 metres and at most once every 20 seconds; if routing is unavailable, the location trail still works.
- Locations older than 60 seconds are labeled stale/offline. Accuracy is only shown when reported by the device; simulated and unreported positions do not claim accuracy.
- The maps use Leaflet, OpenStreetMap street tiles, and Esri satellite tiles with an Esri place-name and boundary overlay. Satellite imagery uses zoom-18 source tiles at zoom 19 to avoid showing unavailable imagery tiles; this may look slightly softer at the highest zoom. An internet connection is needed for scripts, tiles, and routing; map or route failure does not alter booking data. Public map/routing services may change availability or usage terms and do not provide a production service-level guarantee.
- Notifications and tracking use periodic HTTP polling, not WebSockets or push notifications. Notification delivery is in-app only; email and SMS are not configured.
- The project is intended for education and local demonstrations. It does not include payments, production deployment hardening, traffic-aware navigation, or external identity/email services.
- XAMPP's default `root` account with an empty password is not suitable for a public or production server.

## Project structure

```text
technician_tracking/
|-- account/     Customer and technician identity-verification status and resubmission
|-- admin/       Administrator dashboard/profile, document review, complaint review, account/category management, reports/rankings, and live map
|-- api/         JSON endpoints for tracking, notifications, and administrator locations
|-- assets/      CSS, JavaScript, and image assets
|-- auth/        Registration, login, and logout
|-- config/      PDO database connection and local database settings
|-- customer/    Customer dashboard, bookings, complaints, profile, tracking, and reviews
|-- database/    Importable schema, sample data, connection check, and incremental migrations
|-- includes/    Shared session checks, helpers, layout, and navigation
|-- technician/  Technician dashboard, jobs, availability, profile, and history
|-- uploads/     Customer profile images
|-- index.php    Technician search and recommendations
`-- README.md    Setup, demo workflow, limitations, and manual tests
```
