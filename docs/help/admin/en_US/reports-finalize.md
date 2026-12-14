---
title: Finalize Reports
summary: Build the reports again and lock them. Participants see only finalized reports
tags: [reports, finalize, distribution, publish, queue]
---

# Finalize Reports

This page is **step 3** of the three reporting steps:

1. **Analyze → Evaluate Responses** scores the responses.
2. **Analyze → Generate Reports** builds draft reports for review.
3. **Analyze → Finalize Reports** *(this page)* builds the reports
   again and locks them.

> **Participants see only finalized reports.** Until you finalize,
> every report you generate is a draft for your team. After you
> finalize, each participant can download their report from their
> dashboard.

## Open a PT survey

The top table lists every PT survey.

1. Find the survey.
2. Click **View Shipments** in the Action column.

The **Shipments Under PT Survey** panel opens under the row, and
the button changes to **Hide Shipments**. Click it to close the
panel. Opening another survey closes the one that is open.

When you come back to this page, ePT opens the survey you opened
last time. The first time, it opens the newest survey. If every
panel is closed, the first **View Shipments** button pulses so you
can find it.

The panel shows the same columns as **Evaluate PT Survey**. The
last two columns hold the buttons.

## The View & Downloads column

| Button | What it opens | When it shows |
|---|---|---|
| **Results** | Each participant's response and score | At least one participant responded, and no draft or final reports exist yet. After that, **Draft Reports** and **Final Reports** show the results too |
| **Draft Reports** *(amber)* | The draft reports | Reports are generated, not finalized |
| **Final Reports** *(green)* | The finalized reports, with the file of every participant's report and the download counts | The shipment is finalized |
| **Summary** *(green)* | The summary report PDF | The shipment is finalized |

## The Actions column

- **Finalize** opens the finalize page. On that page:
  1. Check **Comment for all Participants of this shipment**.
  2. Fill in **Date of Approval** and **Approved By**. If you leave
     both blank, ePT records you and the current time.
  3. Click **Finalize** to queue the final report job.
- **Create Feedback Form** shows when the shipment collects
  feedback and has no feedback form yet. Build the form, then come
  back and finalize.

A finalized shipment has no buttons in the Actions column.

**Finalize** is disabled when:

- **The reports are not generated.** Generate them on **Analyze →
  Generate Reports** first.
- **The feedback form does not exist.** Click **Create Feedback
  Form**.
- **A job is queued or running.** Wait until it finishes, or
  cancel it. Hover over **Finalize** to see the reason.

## What Finalize does

1. Builds the reports one last time, with the latest scores,
   comment and corrective action file.
2. Marks the shipment **finalized** and records the time.
3. **Shows the reports on each participant's dashboard.**
4. Locks the shipment. You cannot evaluate it, generate reports or
   finalize it again.

You can still change the comment with **Update Comment**. To
replace the summary report PDF, click **Replace Summary Report**
on the shipment in **Analyze → View Finalized Shipments**. Only
admins with the privilege to replace finalized summary reports
see it.

You cannot undo Finalize. Check the draft reports before you
finalize.

## The final report job runs in the background

After you click **Finalize**, the job runs on the server. You do
not need to wait on the page.

While the job runs, the **Shipment Status** column shows its
progress, for example *Finalizing · 37% (480/1,309)*. When the job
ends, the row refreshes and shows **Final Reports** and
**Summary**.

If the job fails, the status column shows a red **Finalization
failed** badge. Hover over it to see the error. The shipment stays
unfinalized, so participants see nothing. Fix the cause, then
finalize again. **Configure → Job Tracking** shows the details.

## When a job is already queued or running

A shipment runs one job at a time. If you finalize while another
job is in progress, ePT does not start a second job:

- If the shipment is being evaluated, ePT refuses. Finalize when
  the evaluation finishes.
- If the evaluation is only queued, ePT asks to remove it from the
  queue and finalize instead.
- If a report job is queued or running, ePT asks to stop it, or
  remove it from the queue, and finalize instead.

Click **OK** to replace the job. Click **Cancel** to keep it.

## Cancel or stop a job

A shipment with a job in progress shows a button under its status,
in the **Shipment Status** column:

- **Cancel** removes a queued job from the queue.
- **Stop** stops a report job that is running. A stopped
  finalization leaves the shipment unfinalized.

The button reads **Cancel** while the job waits in the queue. It
changes to **Stop** when ePT starts the job.

ePT asks you to confirm. The shipment goes back to the stage it
was at before the job.

## After finalize: tell participants

Finalize makes the reports visible. It does not email anyone. To
send the reports to participants, use **Analyze → View Finalized
Shipments**.

## Tips

- **Do not skip the review.** Generate the reports, check the
  drafts, then finalize.
- **Evaluate again before you finalize, not after.** ePT blocks
  evaluation of a finalized shipment.
- **The comment and the corrective action file go into the final
  PDFs.** Check both before you click Finalize.
