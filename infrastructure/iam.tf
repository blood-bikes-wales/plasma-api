resource "google_cloud_run_v2_service_iam_member" "public_invoker" {
  project  = google_cloud_run_v2_service.api.project
  location = google_cloud_run_v2_service.api.location
  name     = google_cloud_run_v2_service.api.name
  role     = "roles/run.invoker"
  member   = "allUsers"
}

resource "google_project_iam_member" "github_deploy" {
  for_each = toset([
    "roles/run.admin",
    "roles/artifactregistry.admin",
    "roles/iam.workloadIdentityPoolAdmin",
    "roles/iam.serviceAccountAdmin",
    "roles/iam.serviceAccountUser",
    "roles/serviceusage.serviceUsageAdmin",
    "roles/resourcemanager.projectIamAdmin",
    "roles/cloudsql.admin",
    "roles/secretmanager.admin",
    "roles/cloudscheduler.admin",
  ])

  project = var.project_id
  role    = each.value
  member  = "serviceAccount:${google_service_account.github_deploy.email}"
}

# State lives in one staging-project bucket. objectAdmin is enough to read/write
# .tfstate, but this resource itself is bucket IAM, so CI also needs getIamPolicy /
# setIamPolicy (storage.admin). Project IAM Admin does not cover GCS bucket policies.
resource "google_storage_bucket_iam_member" "github_deploy_tfstate" {
  bucket = var.tfstate_bucket
  role   = "roles/storage.admin"
  member = "serviceAccount:${google_service_account.github_deploy.email}"
}

resource "google_project_iam_member" "runtime_sql" {
  project = var.project_id
  role    = "roles/cloudsql.client"
  member  = "serviceAccount:${google_service_account.runtime.email}"
}

resource "google_project_iam_member" "runtime_logging" {
  project = var.project_id
  role    = "roles/logging.logWriter"
  member  = "serviceAccount:${google_service_account.runtime.email}"
}

# Cloud Scheduler calls the Cloud Run Jobs API as this account to start the
# nightly scheduled-jobs run, the audit drain, and the audit prune. It can run
# those jobs and nothing else.
resource "google_service_account" "scheduler" {
  project      = var.project_id
  account_id   = "${var.service_name}-scheduler"
  display_name = "Plasma API scheduler trigger"
}

resource "google_cloud_run_v2_job_iam_member" "scheduler_invoker" {
  project  = google_cloud_run_v2_job.scheduled_jobs.project
  location = google_cloud_run_v2_job.scheduled_jobs.location
  name     = google_cloud_run_v2_job.scheduled_jobs.name
  role     = "roles/run.invoker"
  member   = "serviceAccount:${google_service_account.scheduler.email}"
}

resource "google_cloud_run_v2_job_iam_member" "audit_drain_invoker" {
  project  = google_cloud_run_v2_job.audit_drain.project
  location = google_cloud_run_v2_job.audit_drain.location
  name     = google_cloud_run_v2_job.audit_drain.name
  role     = "roles/run.invoker"
  member   = "serviceAccount:${google_service_account.scheduler.email}"
}

resource "google_cloud_run_v2_job_iam_member" "audit_prune_invoker" {
  project  = google_cloud_run_v2_job.audit_prune.project
  location = google_cloud_run_v2_job.audit_prune.location
  name     = google_cloud_run_v2_job.audit_prune.name
  role     = "roles/run.invoker"
  member   = "serviceAccount:${google_service_account.scheduler.email}"
}
