# Glossary

Terms used when talking about this project. Keep definitions short and free of implementation detail unless needed for clarity.

| Term | Meaning |
|------|---------|
| Plasma API | This backend service: the Laravel JSON API for Blood Bikes Wales Plasma tools |
| Plasma Controller | The frontend app controllers use; it signs in with Google and calls Plasma API |
| Blood Bikes Wales | The charity this system serves |
| Google Workspace | The charity’s Google organisation (email domain such as `bloodbikes.wales`) used for sign-in |
| ID token | A short-lived Google login token the Controller app sends to the API to prove who the user is |
| OAuth client | Google Cloud setting that identifies the Controller app for sign-in; its ID must match what the API expects |
| Three Rings (3R) | External system of record for volunteers, roles, and shifts (`3r.org.uk`) |
| Volunteer | A person recorded in Three Rings who may take part in blood bike duties |
| Role (Three Rings) | A duty or permission label in Three Rings (e.g. Controller, Rider - Milk, Trustees). Plasma maps these to its own role names |
| Plasma role | What the API exposes in `/api/me` (`admin`, `controller`, `rider`, `driver`, `trustee`) after matching the user's email to the Three Rings directory |
| Admin role | Local flag on a user that grants the `admin` Plasma role (and implied access to other capabilities); not stored in Three Rings |
| Shift / rota | Scheduled (planned) duty entries from Three Rings; Plasma does not write these |
| Operational shift | Plasma-owned on-duty session: a rider logged on with a bike and mileage |
| Delivery job | A transport request owned by Plasma, from New through collect/deliver. May be a standard courier run or a milk run |
| Standard job | A non-milk delivery (samples, medicines, equipment, and similar) |
| Milk job | A breast-milk collection or transfer. Records quantity in millilitres. A collection from a mother also stores her contact; hospital-to-hospital and milk-bank transfers have no mother |
| Bereavement | A flag that may be set only on a milk job that has a mother |
| Job contents | The managed list of what a job is carrying. Trustees keep the list; each job stores the name it was created with |
| Other contents | The contents entry named Other; the controller must type a short description |
| Tag number | The milk tracker tag recorded when a milk job is collected |
| Job reference | Short display code for a delivery job (for example `JB-1042`) |
| Allocate | Assign a New job to a rider on an active Plasma shift. The rider can be changed until the job is collected |
| Collect | Record that a rider has picked up the package, with a receipt number. Milk jobs also need a tag number |
| Deliver | Record that the package reached its destination and who received it (or that there was no recipient) |
| Scheduled collection | A date and time set on a job for when pickup should happen. Milk collections must be in the future |
| Planned rider | A named rider on a future job before they log on; the job is bound to their shift at logon |
| Recurring run | A trustee template for jobs that repeat on chosen days; overnight the system may create the live jobs for the rostered rider |
| Service area | A Plasma coverage code (for example M or NW) used on jobs and bikes |
| Outbound postcode area | The first part of a UK postcode (for example CF10) mapped to a service area |
| Cancellation reason | A managed reason chosen when a job is cancelled; Other requires a note |
| Blood bike group | A neighbouring charity group that may hand a job over at collection or delivery |
| Bike kept at home | A bike left with the last rider overnight; only that rider can use it until it is returned to the lock-up |
| Relay job | A delivery split into legs between handover (rendezvous) points; each leg is allocated and progressed separately |
| Rendezvous point | A handover location where one relay leg ends and the next begins |
| Directory | Searchable volunteer list (from Three Rings) and bike log (Plasma mileage history) exposed to all Plasma roles |
| Bike log | Plasma record of charity bikes and their mileage readings from shift logoff |
| Sail | Docker-based local development environment for the API (no need to install PHP on the laptop) |
| Auth audit log | Record of failed sign-in attempts kept for security review |
| Staging | Non-production Google Cloud project used to try changes safely (`plasma-staging-502110`) |
| Production | Live Google Cloud project (`plasma-production`) |
| Cloud Run | Google Cloud service that runs the API containers |
| Cloud SQL | Google Cloud managed PostgreSQL database used by staging and production |
| Secret Manager | Google Cloud store for sensitive config such as the app key and OAuth client ID |
| CORS / frontend URL | Setting that lists which website origins (the Controller app) may call the API from a browser |
| Fresh / stale cache | Two levels of remembered Three Rings data: prefer recent data; if Three Rings is unavailable, older cached data may still be used |
| BR-005 / BR-008 | Internal business rules referenced in code: Three Rings access is read-only (GET); degrade gracefully using cached data when needed |
