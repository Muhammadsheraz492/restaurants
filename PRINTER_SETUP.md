# Receipt Printer Setup (POS-80 / Speed-X 80mm thermal)

How to set up an 80mm USB thermal receipt printer (Speed-X SP-201 and other
"POS-80" printers) on a Windows PC so receipts and kitchen slips print the full
width with nothing cut off on the right.

Time needed: about 10 minutes per PC.

---

## What you need

- The printer, its USB cable and power adapter
- An 80mm thermal paper roll
- The **`POS-80 driver`** folder (7 files, includes `pos80.inf`).
  Copy it from a PC where the printer already works, from
  `C:\Windows\System32\DriverStore\FileRepository\pos80.inf_amd64_*\`.
  Or use the driver CD or USB stick that came with the printer.
- Google Chrome
- A POS login with permission to change settings (for step 5)

---

## 1. Connect the printer

1. Load the paper roll, shiny (thermal) side facing the print head.
2. Plug in the power, then connect the USB cable to the PC.
3. Turn the printer on.

## 2. Install the driver

1. Open **Settings → Bluetooth & devices → Printers & scanners**.
2. Click **Add device**, wait a few seconds, then click **Add manually**
   (on older Windows: *"The printer that I want isn't listed"*).
3. Choose **Add a local printer or network printer with manual settings** → **Next**.
4. **Use an existing port:** pick a **`USB00x` (Virtual printer port for USB)**.
   If there are several, pick the highest number. You can change it in step 3
   if the test page does not print.
5. Click **Have Disk… → Browse**, open the `POS-80 driver` folder and select
   **`pos80.inf`** → **OK**.
6. Select **POS-80** → **Next**. If asked, choose
   **Replace the current driver** (or **Use the driver that is currently installed**).
7. Name the printer **`POS-80`** → **Next**. Choose **Do not share** → **Next**.
8. Click **Print a test page** → **Finish**.

## 3. Check the printer port and paper size

1. In **Printers & scanners**, click **POS-80 → Printer properties**.
   - **Ports** tab: if the test page did not print, tick another
     **USB00x** port → **Apply** → **General → Print Test Page**.
     Repeat until it prints.
2. Click **POS-80 → Printing preferences → Advanced…**
   - **Paper size:** `80 x 297mm` (or `80 x 3276mm`).
     Both are really 72mm wide, which matches what the print head can print.
   - Click **OK**.
3. Optional: make it the default printer. Click **POS-80 → Set as default**.
   Turn **off** *"Let Windows manage my default printer"* first, at the bottom
   of Printers & scanners.

## 4. Set up Chrome's print dialog (once per PC)

Open the POS in Chrome, complete or reprint any order, and when the print
dialog opens, set:

| Setting | Value |
|---|---|
| **Destination** | `POS-80` |
| **Pages** | All |
| **Copies** | 1 |
| **Pages per sheet** | `1` |
| **Margins** | **`None`** |
| **Scale** | **`Custom` → `100`** |
| **Background graphics** | Off (not needed; the receipt prints its own black) |
| **Headers and footers** | Off (if shown) |

Click **Print**. Chrome remembers these settings for the POS-80 printer, so
you only do this once per PC.

> The two settings that matter most are **Margins: None** and
> **Scale: 100**. "Default" margins or "Fit to page" shrink or shift the
> receipt and can cut off the right edge.

> **No "Paper size" option?** That is expected. The receipt sets its own
> page size: 72mm wide and exactly as long as the receipt. So the printer
> stops right after the last line instead of feeding out a whole sheet,
> and long orders never split onto a second page.

## 5. Set the receipt width in the POS (once per branch)

1. In the POS go to **Settings → Point of sale**.
2. Under **Receipt printer width**, choose **68 mm (recommended)**.
3. Click **Save**.

This is saved for the whole branch. Every PC of that branch uses it, so
you do not repeat it on a second PC of the same branch.

| What you see on the receipt | What to change |
|---|---|
| Right edge cut off (`1,14` instead of `1,140`) | Choose a **smaller** width: 66 or 64 mm |
| Big empty margin on the right | Choose a **larger** width: 70 or 72 mm |
| 58mm paper roll | Choose **48 mm** |

## 6. Test

Print a receipt for an order with a deal. Check that:

- [ ] The **Total** column shows the full amount (e.g. `1,140`, not `1,14`)
- [ ] **Received** and **Change** show all digits
- [ ] The deal prints as one line, with its items listed under it
- [ ] The *Sheraian Limited* line at the bottom is readable

---

## Optional: print without the dialog (faster at the till)

Chrome can send receipts straight to the default printer, without showing
the print dialog:

1. Make **POS-80** the default printer (step 3.3).
2. Right-click the Chrome shortcut you use for the POS → **Properties**.
3. In **Target**, add a space and `--kiosk-printing` after `chrome.exe"`:
   ```
   "C:\Program Files\Google\Chrome\Application\chrome.exe" --kiosk-printing
   ```
4. Close **all** Chrome windows, then open Chrome from this shortcut.

Chrome then uses the settings saved in step 4. Do step 4 **before** turning
this on.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| Nothing prints | Printer on, paper loaded, lid closed. Try another **USB00x** port (step 3.1). Restart the printer. |
| Prints blank paper | The paper roll is upside down. Turn it so the shiny side faces the head. |
| Right edge cut off | In Chrome: **Margins None**, **Scale 100**. Then lower the **Receipt printer width** (step 5). |
| Text very small | Chrome **Scale** is not 100, or "Fit to page" is on. Set **Custom → 100**. |
| Logo missing | Tick **Background graphics** in Chrome's More settings. |
| Long blank paper after the receipt | Refresh the POS (**Ctrl+Shift+R**) so the browser loads the latest version. The receipt then ends about 5mm after the last line. |
| Two printers called "POS-80" | Both work. Keep the one that prints and remove the other (Printers & scanners → Remove). |
| Dialog keeps choosing another printer | Select **POS-80** once in the dialog, or set it as default (step 3.3). |

---

## Why the edge was being cut off (for reference)

An 80mm roll's print head prints only **72mm** of it. The POS-80 driver's
paper sizes are named "80 x …mm" but are really **71.9mm** wide. The receipt
page used to be declared 80mm wide, so Chrome had to fit an 80mm page onto
72mm paper and the right-hand few millimetres were lost. The receipt page is
now drawn inside the **Receipt printer width** setting (68mm by default) on a
page that is 72mm wide and exactly as long as the receipt. So it always fits
the paper, and no blank paper is fed out after it.
