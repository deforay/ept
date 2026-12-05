---
title: Job Tracking
summary: Follow background jobs such as evaluation and report generation, and cancel a job that is stuck
tags: [jobs, queue, background, reports, evaluation, stuck, cancel]
---

# Job Tracking

This page lists the jobs that ePT runs in the background. These
include evaluation, report generation, certificates and email
sending. The list refreshes every 5 seconds.

## Find out why a job failed

1. Open **Configure → Job Tracking**.
2. Under **Status**, choose **Failed**.
3. Under **Job Type**, choose the kind of job.
4. Hover over **Failed** in the **Status** column. A report
   generation job shows the reason.
5. Fix the cause.
6. Start the job again from the page where you started it.

Other job types show no reason here. To find it, open
**Configure → Log Viewer**. Choose the day the job ran, and
choose the **ERROR** level.

## Cancel a job

1. Find the job in the list.
2. Click **Cancel** in the **Actions** column.
3. Confirm.

What **Cancel** does depends on the job:

| Job | What Cancel does |
| --- | --- |
| **Evaluation**, pending | Removes the job from the queue. The shipment goes back to its previous stage |
| **Evaluation**, processing | Nothing. ePT tells you that you cannot stop an evaluation that has started, because the scores would be left half-updated. Wait until it finishes |
| **Report Generation**, pending | Removes the job from the queue. The shipment goes back to its previous stage |
| **Report Generation**, generating or finalizing | Stops the job within a few seconds. The shipment goes back to its previous stage. A stopped finalization leaves the shipment unfinalized |
| **TB Forms Generation** | Marks the job **Cancelled**, so you can generate the forms again |
| Other jobs | Marks the job **Cancelled**. Work already running on the server goes on |

The **Evaluate**, **Generate Reports** and **Finalize** pages have
the same control. A shipment with a job in progress shows
**Cancel** or **Stop** under its status, in the **Shipment Status**
column. A running evaluation shows neither.

If the job started, finished or was replaced before you confirmed,
ePT changes nothing and tells you. Check the shipment status, then
try again.

## Jobs that stop on their own

Every 15 minutes, ePT checks for jobs that stopped without
finishing, for example after a server restart:

- A report generation job that shows no progress for 5 minutes is
  marked **Failed**. The shipment goes back to its previous stage,
  so you can start the job again.
- An evaluation that stops sending progress puts the shipment back
  to its previous stage.
- A queued job that has not started within 2 hours, or an
  evaluation that started more than 2 hours ago, no longer blocks
  the shipment. You can start a new job for it.

The listing pages show a red **… failed** badge on a shipment
whose last job failed. Hover over it to see the error.

You cannot cancel **Send Emails** rows. To stop a scheduled
email, use **Pause** or **Cancel** on the **Scheduled** tab of
**Email Participants**.

## Filters

| Filter | What it does |
| --- | --- |
| **Job Type** | Shows one kind of job |
| **Status** | Shows **Pending**, **Processing**, **Completed** or **Failed** jobs |
| **Date Range** | Shows jobs started in this period. The default is the last 6 months |
| **Reset** | Clears the filters and restores the default period |

Click **Refresh Now** to reload the list at once.

## Job types

| Job Type | What the job does |
| --- | --- |
| **Report Generation** | Generates or finalizes the reports for a shipment |
| **Evaluation** | Evaluates a shipment |
| **Certificate Generation** | Generates certificates |
| **Email Reports** | Emails reports to participants |
| **Send Emails** | Sends the emails queued on one day. Each row is one day |
| **TB Forms Generation** | Generates the TB forms for a shipment |
| **Bulk Password Reset** | Resets many passwords at once |
| **Scheduled Job** | Any other background job |

Hover over the job type to see more detail.

## Columns

| Column | What it shows |
| --- | --- |
| **Job Type** | The kind of job |
| **Reference** | The shipment code, or the day for **Send Emails**. For report generation, click it to open the shipment's reports |
| **Status** | The job's status. A spinning icon means the job is running |
| **Progress** | For report generation, the participant reports done and the summary report. For **Send Emails**, the emails sent and how many failed |
| **Requested By** | The admin who started the job, or **System** |
| **Started At** | How long ago the job started. Hover to see the date and time |
| **Ended At** | How long ago the job ended |
| **Duration** | How long the job ran |
| **Actions** | **Cancel**, for a job that has not finished |

## Statuses

| Status | Meaning |
| --- | --- |
| **Pending** | The job waits to start |
| **Processing**, **Generating**, **Finalizing** | The job is running |
| **Completed**, **Reports Generated**, **Finalized** | The job finished |
| **Failed** | The job stopped with an error |
| **Cancelled** | An admin cancelled the job |

If **Send Emails** shows failed emails, open **Configure → Failed
Emails** to see why.
