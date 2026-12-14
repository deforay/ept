---
title: View / Re-Evaluate Shipment
summary: See each participant's response to a shipment, change results, and add a shared comment
tags: [evaluate, re-evaluate, view, participants, manual-override]
---

# View / Re-Evaluate Shipment

You reach this page by clicking **Results** on a shipment in
**Evaluate PT Survey**. It shows every participant's response for
that one shipment. From here you can:

- Re-score the whole shipment.
- Edit or change a single participant's result.
- Attach a corrective action file.
- Write a comment that all participants will see.

## At the top of the page

- **You are currently evaluating** *(shipment code)* — tells you
  which shipment you are looking at.
- **Re-Evaluate** *(red button)* queues a new evaluation of this
  shipment. When the job is queued, ePT returns to **Evaluate PT
  Survey**. If a job for this shipment is already queued or
  running, ePT tells you which one and can offer to replace it.
  Disabled after the shipment is finalized.
- **Back** — returns to **Evaluate PT Survey**.
- A small table shows the **Scheme Type**, **PT Survey Code** and
  **Date**.

## Keep or clear manual overrides

If some labs have a manual override, **Re-Evaluate** first lists
them under **Keep these overrides**. Each row shows the lab, its
Lab ID, the overridden result and score, and when the override was
saved.

- Leave a lab ticked to keep its override. Its result, score,
  findings and corrective actions stay as you saved them.
- Untick a lab to evaluate it again from its responses. Its
  override is removed.

An override does not count a lab that did not respond, responded
late or did not test. Evaluation excludes those labs whatever the
override, and the list says so next to them. A response saved as a
draft counts as no response. To count a late response, extend the
shipment's deadline and untick the lab.

Click **Re-evaluate** to queue the job, or **Cancel** to change
nothing. When the job finishes, **Job Tracking** shows how many
overrides it kept and cleared.

Re-evaluation from the scheme settings pages, or from the **Needs
re-evaluation** banner, keeps every override.

## Corrective Action Files and shared comment

Just below the header there is a small form. Both fields apply to
**every** participant in this shipment and both appear in the
final reports.

### Corrective Action Files

One file (usually a PDF) for participants who did not pass. It
explains what to do next.

- Click **Choose file** to pick a file from your computer.
- Only one file is kept per shipment. Uploading a new file
  replaces the old one.
- A **Corrective Action** download button shows up next to the
  participant's report, so they get this guidance with their
  result.
- To remove the file, just upload a new one in its place.

### Comment for all Participants of this shipment

A free-text note that appears on every participant's report.
Common uses:

- Explain a problem with a sample.
- Sum up how everyone did overall.
- Flag a known issue with the panel.

The text box always shows the current saved comment. Saving
replaces the old comment — there is only one comment per
shipment. If you need to keep the old text, copy it out first.

### Update File & Comment

One button saves both fields together. You can save the comment
on its own without picking a file. You can edit and save as many
times as you like, until the shipment is finalized.

## Filter to only changed results

In the filters above the table, set **Manually overridden only**
to see only the rows you have changed by hand.
Handy when you want a final review before generating reports.

## Participants table

One row per participant, with these columns:

- **Participant/Tester** — lab name and ID.
- **Response Score** — score from the test results.
- **Documentation Score** — score from documentation questions.
- **Result** — Pass, Fail, or Excluded. A row with a manual
  override shows an **Overridden** badge.
- **Response Status** — whether the participant responded.
- **Responded On** — when they submitted.
- **Last Modified** — when the row was last changed.
- **Action** — per-row buttons (see below).

## Action buttons on each row

- **Edit** — open the participant's response form so you can
  correct typos or obvious entry errors on their behalf. Your
  changes are marked as a manual change.
- **Delete** — clear the participant's response so they can
  re-submit. You will be asked to confirm.
- **Download Corrective Action** — shown on a failed row that has
  a corrective action file.
- **Approve Late Submission** and **Reject** — shown on a response
  sent after the deadline that waits for your decision.

## Review a late submission

A participant who started before the deadline and submitted after
it is held for review.

1. Open the filters and set **Response status** to **Late
   Submission (pending approval)**.
2. Click **Edit** on the row to check the response.
3. Click **Approve Late Submission** to count it, or **Reject**
   to leave it out. You can still approve a rejected response
   later.
4. Evaluate the shipment again so the scores include the
   decision.

## Tips

- **Re-Evaluate after any change.** Editing a row or changing a
  result does not re-score the whole shipment on its own. Click
  **Re-Evaluate** so the totals on the previous page match.
- **Use the comment and corrective action file** whenever many
  participants struggled. Both appear in the PDFs they receive.
- **After finalize, this page is read-only.** Re-Evaluate is
  disabled and your edits no longer reach participants.
