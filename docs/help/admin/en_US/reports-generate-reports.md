---
title: Generate Reports
summary: Build draft per-participant and summary reports for internal review (not yet visible to participants)
tags: [reports, generate, distribution, draft, queue]
---

# Generate Reports

This page is **step 2** of the three reporting steps:

1. **Analyze → Evaluate Responses** scores the responses.
2. **Analyze → Generate Reports** *(this page)* builds draft
   reports for review.
3. **Analyze → Finalize Reports** builds the reports again and
   locks them. Participants see the reports only after this step.

Reports built here are **drafts**. Check the formatting, scores,
comments, charts and corrective action notes before you finalize.
**Participants do not see the drafts.**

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
| **Draft Reports** *(amber)* | The draft reports. The page is marked DRAFT | Reports are generated, not finalized |
| **Final Reports** *(green)* | The finalized reports | The shipment is finalized |

## The Actions column

| Shipment stage | Buttons |
|---|---|
| Evaluated, no reports yet | **Generate Reports** |
| Reports generated | **Finalize**, **Regenerate Reports** |
| Finalized | None. Use **Analyze → Finalize Reports** for downloads |

- **Generate Reports** queues a report job for the shipment.
- **Regenerate Reports** builds the drafts again with the latest
  evaluation, comment and corrective action file.
- **Finalize** opens the finalize page. There you record who
  approved the results, then finalize.

**Generate Reports** is disabled until the shipment is evaluated.
Evaluate it on **Analyze → Evaluate Responses** first.

## Report jobs run in the background

After you click **Generate Reports** or **Regenerate Reports**,
the job runs on the server. You do not need to wait on the page.
You can leave and come back later.

While the job runs, the **Shipment Status** column shows its
progress, for example *Generating · 37% (480/1,309)*. The row
refreshes on its own when the job ends.

A survey with thousands of participants can take several minutes.
Different shipments can generate at the same time.

If the job fails, the status column shows a red **Report
generation failed** badge. Hover over it to see the error. Fix
the cause, then click **Generate Reports** again. **Configure →
Job Tracking** shows the details.

## When a job is already queued or running

A shipment runs one job at a time. While a job runs, **Draft
Reports** is hidden and **Finalize** is disabled.

If you click **Generate Reports** or **Regenerate Reports** while a
job is in progress, ePT does not start a second job:

- If the shipment is being evaluated, ePT refuses. Generate the
  reports when the evaluation finishes.
- If the evaluation is only queued, ePT asks to remove it from the
  queue and generate the reports instead.
- If a report job is queued or running, ePT asks to stop it, or
  remove it from the queue, and start it again.

Click **OK** to replace the job. Click **Cancel** to keep it.

## Cancel or stop a job

A shipment with a job in progress shows a button under its status,
in the **Shipment Status** column:

- **Cancel** removes a queued job from the queue.
- **Stop** stops a report job that is running. You can generate
  the reports again later.

The button reads **Cancel** while the job waits in the queue. It
changes to **Stop** when ePT starts the job.

ePT asks you to confirm. The shipment goes back to the stage it
was at before the job.

You cannot stop an evaluation that has started. Wait until it
finishes.

## What gets produced

Each job writes:

- **Per-participant reports**: one PDF per participant, with the
  result, scores, comments and corrective action note.
- **Summary report**: one PDF for the shipment, with overall
  statistics, charts and the pass and fail breakdown.

Participants can download their report from their dashboard after
you finalize.

## Tips

- **Generate, review, then finalize.** You cannot undo Finalize.
- **Regenerate after every change.** Editing a comment, replacing
  a corrective action file or evaluating again does not rebuild
  the PDFs. Click **Regenerate Reports** for new drafts.
