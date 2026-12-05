---
title: Evaluate PT Survey
summary: Score participant responses, then generate and finalize reports
tags: [evaluate, evaluation, reports, finalize, re-evaluate]
---

# Evaluate PT Survey

Come here to **evaluate** participant responses. Evaluation applies
the scoring rules and works out the score and the pass or fail
result of every participant.

You can evaluate a shipment as many times as you need. Each
evaluation uses the latest responses and the latest rules.
**Participants see nothing until you generate and finalize the
reports.**

## Step 1: open a PT survey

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

## Step 2: read the shipments panel

The panel lists every shipment in the survey.

| Column | What it shows |
|---|---|
| Shipment Code, Scheme | The shipment |
| No. of Samples | The samples in the panel |
| No. of Participants | The labs in the shipment |
| No. of Responses | The labs that responded |
| Response% | The response rate |
| Number Passed | The passes from the latest evaluation. Zero until you evaluate |
| Shipment Status | The stage of the shipment. See **Shipment status** below |
| View & Downloads | What you can look at: results and reports |
| Actions | What you can do next |

## The View & Downloads column

| Button | What it opens | When it shows |
|---|---|---|
| **Results** | Each participant's response and score. See **View / Re-Evaluate Shipment** | At least one participant responded |
| **Draft Reports** *(amber)* | The draft reports, for review. Participants cannot see them | Reports are generated, not finalized |
| **Final Reports** *(green)* | The finalized reports | The shipment is finalized |

## The Actions column

The solid button is the next step. The outlined buttons after it
repeat an earlier step or do something on the side.

The steps are always in this order:

> **Evaluate** → **Generate Reports** → **Finalize**

| Shipment stage | Next step | Other buttons |
|---|---|---|
| Responses received, not evaluated | **Evaluate** | **Remind** |
| Evaluated | **Generate Reports** | **Re-Evaluate**, **VL Range**, **Remind** |
| Reports generated | **Finalize** | **Re-Evaluate**, **Regenerate Reports**, **VL Range**, **Remind** |
| Finalized | None | None |

- **Evaluate** and **Re-Evaluate** queue an evaluation job. The
  row shows **Queued for evaluation**, then **Evaluating**.
- **Generate Reports** and **Regenerate Reports** queue a report
  job. The reports are drafts.
- **Finalize** opens the finalize page. There you record who
  approved the results, then finalize.
- **VL Range** shows only for VL shipments. It opens the manual
  reference-range editor. Set the ranges before you generate
  reports, because they change pass or fail.
- **Remind** emails the labs that have not responded. The label
  shows how many there are. It shows only while responses are
  open: before the deadline, and before the shipment is finalized
  or cancelled. Each click sends one email to each lab.
- **Create Feedback Form** replaces **Finalize** when the shipment
  collects feedback and has no feedback form yet. Build the form
  first. Finalize stays disabled until the form exists.

If no participant has responded, the Actions column is empty.

**After you finalize a shipment, you cannot evaluate it again.**
Finalize locks the shipment and shows the reports to participants.
Check the draft reports before you finalize.

## Shipment status

The Shipment Status column shows the stage: *Shipped*,
*Evaluated*, *Reports Generated* or *Finalized*.

While a job runs for the shipment, the column names the job:

| Status | Meaning |
|---|---|
| **Queued for evaluation** | The evaluation waits to start |
| **Evaluating** | The evaluation is running |
| **Queued**, **Generating**, **Finalizing** | A report job waits or runs. A running job shows its progress, for example *Generating · 37% (480/1,309)* |

The row refreshes on its own when the job ends.

Two badges can show under the status:

- **Needs re-evaluation** means new responses arrived after the
  last evaluation. Click **Re-Evaluate**.
- **Evaluation failed**, **Report generation failed** or
  **Finalization failed** *(red)* means the last job stopped with
  an error. Hover over the badge to see the error. Start the job
  again. **Configure → Job Tracking** shows the details. The badge
  goes away after the next successful evaluation.

## When a job is already queued or running

A shipment runs one job at a time. Different shipments can run at
the same time.

While a job runs, **Results** and **Draft Reports** are hidden and
**Finalize** is disabled. If you click **Evaluate**, **Generate
Reports** or **Regenerate Reports**, ePT does not start a second
job. It tells you which job is in progress, and it can offer to
replace it:

| In progress | You click | What ePT does |
|---|---|---|
| Evaluation, queued | Re-Evaluate | Nothing. The evaluation is already queued |
| Evaluation, queued | Generate Reports | Asks to remove the evaluation from the queue and generate the reports instead |
| Evaluation, running | Re-Evaluate | Asks to evaluate again when this evaluation finishes |
| Evaluation, running | Generate Reports | Refuses. Generate the reports when the evaluation finishes |
| Report job, queued or running | Re-Evaluate or Generate Reports | Asks to stop the report job, or remove it from the queue, and start yours instead |

Click **OK** to replace the job. Click **Cancel** to keep it.

## Cancel or stop a job

A shipment with a job in progress shows a button under its status,
in the **Shipment Status** column:

- **Cancel** removes a queued job from the queue.
- **Stop** stops a report job that is running.

The button reads **Cancel** while the job waits in the queue. It
changes to **Stop** when ePT starts the job.

ePT asks you to confirm. The shipment goes back to the stage it
was at before the job.

You cannot stop an evaluation that has started, because the
scores would be left half-updated. Wait until it finishes.

## Tips

- **Evaluate as often as you need.** Each evaluation replaces the
  previous scores. Participants see only what you finalize.
- **Generate reports before you finalize**, so you can check the
  PDFs. You cannot undo Finalize.
- **If a job failed, start it again from this page.** You do not
  need to fix anything in the database.
