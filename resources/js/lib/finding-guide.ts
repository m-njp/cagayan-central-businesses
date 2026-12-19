import type { ReportDifferenceFamily } from '@/types/finance';

// One source for the names and explanations on Report Differences: the table, the findings view and the guide.

export const FAMILIES: Record<
    ReportDifferenceFamily,
    { label: string; meaning: string; responsibility: string }
> = {
    report: {
        label: 'Within the Report',
        meaning:
            'The Executive Summary contradicts itself as published: an amount printed with a misplaced comma, an Increase (Decrease) column that does not equal the difference between the two years, a Statement of Financial Position that does not balance, or year headings that do not match the report.',
        responsibility:
            'These are features of the published document. They do not establish which figure is correct, and they are not audit findings on the use of funds. The system reads the Executive Summary only, so its checks are not final: the Financial Statement workbooks, which it does not read, may explain a difference. The summary as published should still agree with itself, so each contradiction needs an explanation.',
    },
    between_reports: {
        label: 'Between Reports',
        meaning:
            'Two Annual Audit Reports show different amounts for the same municipality, line and year. Each report shows the current year and, for comparison, the year before; the comparison column of a later report can differ from the earlier report.',
        responsibility:
            'A later report may correct an earlier one (a restatement). The later report prevails, and the earlier amount is kept as history.',
    },
    reading: {
        label: 'Extraction Limits',
        meaning:
            'The system could not read part of the PDF with certainty: its text is split, damaged or scanned, or its two PDF readers disagree.',
        responsibility:
            'These are limits of the automated reading, not errors by the Commission on Audit or the municipality. The printed page may be correct.',
    },
};

export const FAMILY_LABELS = Object.fromEntries(
    Object.entries(FAMILIES).map(([family, entry]) => [family, entry.label]),
) as Record<ReportDifferenceFamily, string>;

type FindingEntry = {
    kind: string;
    family: ReportDifferenceFamily;
    title: string;
    // One everyday sentence for the flag beside a figure; the guide keeps the full check and effect.
    plain: string;
    checks: string;
    example: string;
    effect: string;
    // What the reviewer does on the page before signing off, for a finding only a person can settle (PERSON_CONFIRMS).
    reviewerStep?: string;
};

export const FINDINGS: FindingEntry[] = [
    {
        kind: 'malformed_amount',
        family: 'report',
        title: 'Amount Printed Incorrectly',
        plain: 'The report printed this amount with a typing error, so it was not recorded.',
        checks: 'Every amount must be a valid peso amount: commas between thousands and a period before the centavos.',
        example:
            'Santa Praxedes 2016 prints Income as 48,014,545,75, with a comma where the period belongs.',
        effect: 'The row is held back and nothing is recorded for it. A reviewer reads the amount from the page and enters it.',
    },
    {
        kind: 'unreadable_change',
        family: 'report',
        title: 'Change Column Printed Incorrectly',
        plain: "The report's change from last year has a typing error. The yearly amounts were read normally.",
        checks: 'The Increase (Decrease) and percentage columns must hold valid figures.',
        example: 'Alcala 2014 prints a change of (5732,109.29).',
        effect: 'The amounts for both years are read normally. Sign-off is not affected.',
    },
    {
        kind: 'change_mismatch',
        family: 'report',
        title: 'Change Column Does Not Agree',
        plain: "The report's change from last year does not match its two yearly amounts. The amounts are kept as printed.",
        checks: 'For each line, the current-year amount less the prior-year amount must equal the Increase (Decrease) column, within one peso.',
        example:
            'Sanchez Mira 2016: Total Assets of ₱190,816,666.66 less ₱164,777,449.29 is ₱26,039,217.37, but the report shows an increase of ₱21,271,960.61.',
        effect: 'The amounts for both years are recorded as printed. Only the change column is inconsistent, so sign-off is not affected. The workbooks may explain the gap; the published summary still needs an explanation.',
    },
    {
        kind: 'balance_mismatch',
        family: 'report',
        title: 'Financial Position Does Not Balance',
        plain: 'In the report, Assets do not equal Liabilities plus Government Equity.',
        checks: 'Total Assets must equal Total Liabilities plus Government Equity, within one peso.',
        example:
            'Gattaran 2014, for 2013: Total Assets of ₱172,874,738.39 against Liabilities plus Equity of ₱159,595,296.19, a difference of ₱13,279,442.20.',
        effect: 'Assets for that year are not signed off automatically. A reviewer confirms each amount on the page. The workbooks may explain the gap; the published summary still needs an explanation.',
    },
    {
        kind: 'net_income_mismatch',
        family: 'report',
        title: 'Net Income Does Not Agree',
        plain: 'In the report, Income minus Expenses does not equal the Net Income it prints.',
        checks: 'Income less Expenses must equal the Net Income shown in the report.',
        example:
            'Amulung 2025, for 2024: Income less Expenses is ₱6,256,992.08, but the report shows a net loss of (₱6,588,299.25).',
        effect: 'The system computes Net Income from Income and Expenses and never uses the printed figure, so published figures are not affected. The workbooks may explain the gap; the published summary still needs an explanation.',
    },
    {
        kind: 'unexpected_negative',
        family: 'report',
        title: 'Negative Amount',
        plain: 'An amount that is normally positive is printed as negative.',
        checks: 'Assets, Liabilities, Income, Expenses and the budget lines should never be negative.',
        example: 'A report that prints Total Liabilities in parentheses.',
        effect: 'For review. The amount is recorded as printed.',
    },
    {
        kind: 'budget_order_mismatch',
        family: 'report',
        title: 'Budget Amounts Out of Order',
        plain: 'A budget amount is larger than the amount it should fit within.',
        checks: 'In one period, Obligations do not exceed Allotments, and Allotments do not exceed Appropriations.',
        example:
            'Baggao 2025 prints Current Allotments of ₱712,229,887.52, which is ₱2.00 more than its Current Appropriations of ₱712,229,885.52.',
        effect: 'For review. The amounts are recorded as printed.',
    },
    {
        kind: 'conflicting_values',
        family: 'report',
        title: 'Line Reported Twice',
        plain: 'The same line appears twice with different amounts.',
        checks: 'Each line must appear once in the table, or with the same amounts each time.',
        example:
            'Alcala 2014 shows two Total Expenses rows with different amounts.',
        effect: 'Neither row is published until a reviewer decides which applies.',
    },
    {
        kind: 'header_year_mismatch',
        family: 'report',
        title: 'Column Years Do Not Match Report',
        plain: 'The years printed above the amounts do not match the year of the report.',
        checks: 'The two amount columns must be headed with the report year and the year before.',
        example:
            'A 2017 report whose columns are headed 2016 and 2015. Either the headings or the amounts are wrong; the report alone cannot show which.',
        effect: 'The amounts are not signed off automatically. A reviewer compares them with the neighbouring reports.',
    },
    {
        kind: 'header_year_context_changed',
        family: 'report',
        title: 'Column Years Change Within Table',
        plain: 'The years printed above the amounts change partway through the table.',
        checks: 'Every heading within the Financial Highlights table must name the same two years.',
        example:
            'A table headed 2021 and 2020 whose budget section is headed 2020 and 2019.',
        effect: 'The rows under the later heading are held back unless another report proves which years they belong to.',
    },
    {
        kind: 'header_years_stale',
        family: 'report',
        title: 'Outdated Column Years',
        plain: "Some amounts are printed under last year's year headings. The earlier report shows which years they belong to.",
        checks: 'A later heading one year behind the report is compared with the previous report.',
        example:
            'Alcala 2021 heads its budget rows 2020 and 2019. The 2020 report shows ₱197,549,721.31 for 2020, the same as the second column, and the 2022 report shows ₱211,666,466.12 for 2021, the same as the first. The amounts were therefore assigned to 2021 and 2020.',
        effect: 'The amounts are recorded under the years that the other reports prove. A reviewer should confirm them on the page.',
    },
    {
        kind: 'header_years_repeated',
        family: 'report',
        title: 'Same Year on Both Columns',
        plain: 'Both sets of amounts are printed under the same year.',
        checks: 'The two amount columns must carry different years.',
        example: 'Both columns of a 2018 table headed 2018.',
        effect: 'The years are assigned from the report year and are not signed off automatically.',
    },
    {
        kind: 'column_order_changed',
        family: 'report',
        title: 'Column Order Changes',
        plain: 'The table switches the order of the two years partway through. Each row was read in its own order.',
        checks: 'Every heading must list the years in the same order.',
        example:
            'A table that lists 2025 then 2024, then 2024 then 2025 further down.',
        effect: 'Each row is read in the order of the heading above it. Sign-off is not affected.',
    },
    {
        kind: 'document_year_mismatch',
        family: 'report',
        title: 'Report Year Does Not Match',
        plain: 'The table seems to describe a different year than this report.',
        checks: 'The financial highlights must describe the year ended December 31 of the report year.',
        example:
            'A 2019 report whose highlights refer to the year ended December 31, 2018.',
        effect: 'All rows are held back until a reviewer confirms which year the table describes.',
    },
    {
        kind: 'identity_text_conflict',
        family: 'report',
        title: 'Another Municipality Named',
        plain: 'One paragraph names another municipality. The figures stay under this one.',
        checks: 'The title, introduction and audit scope paragraph must name the same local government.',
        example:
            'Lasam 2017 introduces Lasam, but its audit scope paragraph says the audit covered the Municipality of Abulug, wording apparently carried over from another report.',
        effect: 'The figures are kept under the municipality named in the title and introduction. Sign-off is not affected.',
    },
    {
        kind: 'minor_difference',
        family: 'report',
        title: 'Difference of One Peso or Less',
        plain: 'A total is off by one peso or less, usually from rounding.',
        checks: 'Every total, balance and change column is compared to the centavo.',
        example:
            'A report whose Total Assets are ₱0.32 more than Total Liabilities plus Government Equity.',
        effect: 'Listed so reviewers know. A difference of ₱1.00 or less does not hold sign-off; a larger one does.',
    },
    {
        kind: 'duplicate_across_governments',
        family: 'reading',
        title: 'Same Amount Under Two Governments',
        plain: "Another municipality's report shows the exact same amount.",
        checks: 'No amount may be recorded for the same line and year under two different governments.',
        example:
            'Income of ₱2,540,951.56 recorded for both Enrile and Solana for 2018.',
        effect: 'Both figures wait for a reviewer; neither side is presumed right.',
    },
    {
        kind: 'implausible_change',
        family: 'reading',
        title: 'Change of More Than Three Times',
        plain: 'The amount is more than three times, or less than a third of, the amount the year before.',
        checks: 'A figure of ₱1,000,000 or more is compared with the year before.',
        example:
            'Continuing Obligations of ₱31,396,189.10 for 2016 against ₱2,267,803.37 for 2015.',
        effect: 'The figure waits for a reviewer to confirm it against the source. A real change can be this large.',
    },
    {
        kind: 'municipality_mismatch',
        family: 'report',
        title: 'Different Local Government',
        plain: 'The report names a different municipality.',
        checks: 'The opening pages must name the municipality the report is filed under.',
        example:
            'A report filed under Claveria whose opening pages describe Abulug.',
        effect: 'All figures are held back until the source document is confirmed.',
    },
    {
        kind: 'province_mismatch',
        family: 'report',
        title: 'Different Province',
        plain: 'The report names a different province.',
        checks: 'The opening pages must name the Province of Cagayan when they name a province.',
        example: 'A report for Rizal, Nueva Ecija filed under Rizal, Cagayan.',
        effect: 'All figures are held back until the source document is confirmed.',
    },
    {
        kind: 'no_highlights_section',
        family: 'reading',
        title: 'Highlights Table Not Found',
        plain: 'The summary table was not found, so nothing was recorded from this report.',
        checks: 'The report must hold a Financial Highlights table the system can find.',
        example:
            'A PDF whose pages hold the audit opinion but no Financial Highlights table.',
        effect: 'Nothing is recorded from the report. A reviewer enters the amounts from the page.',
    },
    {
        kind: 'year_order_unproven',
        family: 'reading',
        title: 'Column Years Not Confirmed',
        plain: 'It is not clear which amounts are for this year and which are for last year.',
        checks: 'When Income and Expenses both show an Increase (Decrease) equal to the prior-year amount less the current-year amount, the previous or next report must confirm which column holds which year.',
        example:
            'Gattaran 2024 uploaded before its 2023 report is on record: the reversed change column alone cannot show that the columns are printed in the order 2023 and 2024.',
        effect: 'Every figure in the report is held for a reviewer, who confirms the column order on the page.',
    },
    {
        kind: 'restated',
        family: 'between_reports',
        title: 'Prior-Year Figure Restated',
        plain: 'A later report printed a different amount for this year. The later report is used.',
        checks: "Each report's prior-year column is compared with the amount the previous report showed for its own year.",
        example:
            'Sanchez Mira Expenses for 2015: the 2015 report shows ₱65,588,576.68, while the 2016 report shows ₱65,372,576.88 for 2015.',
        effect: 'The later report prevails, and the earlier amount is kept as history. A difference of ₱1.00 or less is signed off automatically with the later amount and stays listed here; a larger one waits for a reviewer.',
    },
    {
        kind: 'repeats_previous_year',
        family: 'between_reports',
        title: 'Prior-Year Figure Repeated',
        plain: "This year's amount is the same as last year's, so the two years may be swapped.",
        checks: "A current-year amount must not repeat the previous report's amount for its own year.",
        example:
            'Piat 2015 shows ₱23,361,451.34 for 2015, the same amount the 2014 report shows for 2014.',
        effect: 'The column headings may be reversed or the amount carried forward. The figure is not signed off automatically.',
    },
    {
        kind: 'header_years_swapped',
        family: 'between_reports',
        title: 'Columns Reversed',
        plain: 'The report printed the two years in reverse order. The amounts were moved to the right years.',
        checks: 'Column order is tested against the previous report and the Increase (Decrease) column.',
        example:
            'Gattaran 2024 heads its columns 2024 and 2023 but prints the 2023 amounts first, which both the 2023 report and the change column confirm.',
        effect: 'The amounts are assigned to the years those reports confirm.',
    },
    {
        kind: 'blank_cell_placed',
        family: 'between_reports',
        title: 'Year Taken From Another Report',
        plain: 'The row had only one amount. Another report showed which year it belongs to.',
        checks: 'A row with one amount and a blank cell is compared with the reports before and after it.',
        example:
            'Gonzaga 2018 prints one Continuing Allotments amount, ₱34,672,230.07, which the 2017 report shows as its own 2017 amount.',
        effect: 'The amount is recorded for the year the other report proves, and the blank year as not reported. Confirm against the page.',
    },
    {
        kind: 'engine_disagreement',
        family: 'reading',
        title: 'PDF Readers Disagree',
        plain: 'Two readings of the PDF found different amounts.',
        checks: 'Every amount is read by two independent PDF readers, which must find the same amount on the same line and page.',
        example:
            'Rizal 2018 prints its 2017 column cut off (₱69,619,374.5), and the hidden text holds other digits, so the readers disagree.',
        effect: 'The figure is not signed off automatically. A reviewer confirms the amount on the page.',
    },
    {
        kind: 'read_with_fallback_engine',
        family: 'reading',
        title: 'Read by Second PDF Reader',
        plain: 'The PDF was read a second way because the first reading missed some lines.',
        checks: 'When the first reader cannot read the whole table, the second reader is used and checked against the first.',
        example:
            'Santo Niño 2019, whose budget rows print their Current label two lines below the amounts.',
        effect: 'Sign-off is not affected when the amounts are confirmed.',
    },
    {
        kind: 'read_by_position',
        family: 'reading',
        title: 'Placed by Position',
        plain: 'The amount was placed under its year by where it is printed on the page. A person still checks it.',
        checks: 'Only for a row the text could not settle. The amount must sit under one year, learned from the other rows on the same page, the second PDF reader must read the same digits there, and the report must still add up.',
        example:
            'Buguey 2020 prints one Continuing Allotments amount, ₱3,717,797.95, where every other 2019 amount on its page ends, so it is recorded for 2019.',
        effect: 'The amount is recorded for that year but never signed off automatically. A reviewer confirms it on the page. When the report before or after agrees, it becomes Year Taken From Another Report.',
        reviewerStep:
            'Check each amount against the year printed above it before signing off.',
    },
    {
        kind: 'incomplete_row',
        family: 'reading',
        title: 'Row Split in PDF Text',
        plain: 'A row is split across lines in the file, so it was not recorded.',
        checks: "A row's label and amounts must be readable together.",
        example:
            'Rizal 2018 prints its Assets row correctly on paper, but the PDF text runs its amounts into each other.',
        effect: 'The row is held back. A reviewer reads the amounts from the page.',
    },
    {
        kind: 'blank_cell',
        family: 'reading',
        title: 'One Amount in a Row',
        plain: 'The row has only one amount, and its year is not clear.',
        checks: 'Each row must show an amount or a dash for both years.',
        example:
            "Buguey 2020 prints one Continuing Allotments amount and leaves the other year's cell blank.",
        effect: "The row is held back unless the report before or after it, or the amount's place under a year on the page, shows which year it belongs to.",
    },
    {
        kind: 'cell_unexplained',
        family: 'reading',
        title: 'Amount Not Accounted For',
        plain: 'An amount is missing and no reason was found.',
        checks: 'Income, Expenses, Assets, Liabilities and Government Equity must each be read for both years, or explained by another finding.',
        example:
            'A line read for the current year whose prior-year amount is missing without a reason.',
        effect: 'Nothing is recorded for that year. A reviewer reads the amount from the page.',
    },
    {
        kind: 'line_not_found',
        family: 'reading',
        title: 'Line Not Found',
        plain: 'This line was not found in the report.',
        checks: 'Income, Expenses, Assets, Liabilities and Government Equity are expected in every report.',
        example: 'Baggao 2014, where Government Equity could not be read.',
        effect: 'Nothing is recorded for the line. A reviewer may enter it from the page.',
    },
    {
        kind: 'province_unconfirmed',
        family: 'reading',
        title: 'Province Not Stated',
        plain: 'The report does not name the province. It was matched by municipality name.',
        checks: 'The opening pages are searched for the Province of Cagayan.',
        example:
            'Most older reports name the municipality without the province.',
        effect: 'For information only. The report was matched by municipality name and its entry in the source register.',
    },
    {
        kind: 'municipality_unconfirmed',
        family: 'reading',
        title: 'Municipality Not Stated',
        plain: 'The report does not clearly name the municipality.',
        checks: 'The opening pages are searched for the municipality the report is filed under.',
        example: 'A report whose opening pages use only "the Municipality".',
        effect: 'For information only. Confirm the municipality on the page.',
    },
    {
        kind: 'header_years_missing',
        family: 'reading',
        title: 'Column Years Not Readable',
        plain: 'The years above the amounts could not be read, so this year and last year were assumed.',
        checks: 'The year headings of the two amount columns must be readable.',
        example: 'Iguig 2017, whose year headings are split across lines.',
        effect: 'The years are assigned from the report year and are not signed off automatically. When the headings can be matched to the amounts by where they are printed, the finding becomes Placed by Position.',
    },
    {
        kind: 'no_financial_rows',
        family: 'reading',
        title: 'No Table Rows Read',
        plain: 'No rows could be read from the table.',
        checks: 'The Financial Highlights table must yield at least one row.',
        example: 'A report whose table is an image.',
        effect: 'Nothing is recorded. A reviewer enters the amounts from the page.',
    },
    {
        kind: 'page_without_text',
        family: 'reading',
        title: 'Page Without Text',
        plain: 'A page has no readable text. It may be blank or a scanned image.',
        checks: 'Every page must have readable text.',
        example: 'A blank or scanned page.',
        effect: 'For information only, unless the page holds the table.',
    },
    {
        kind: 'change_sign_reversed',
        family: 'report',
        title: 'Change Worked Out in Reverse',
        plain: "The report's change from last year is worked out the other way round. The amounts are kept as printed.",
        checks: 'The Increase (Decrease) column normally shows the current-year amount less the prior-year amount.',
        example:
            'Abulug 2014 shows (₱18,244,321.52) for Current Appropriations, the 2013 amount less the 2014 amount.',
        effect: 'For information only. The amounts for both years are recorded as printed.',
    },
    {
        kind: 'value_not_reported',
        family: 'report',
        title: 'Not Reported',
        plain: 'The report prints a dash or leaves the cell empty for this year, so it is recorded as not reported, never as zero.',
        checks: 'A dash or an empty cell is read as not reported.',
        example:
            'Rizal 2014 prints a dash for Continuing Appropriations in 2014.',
        effect: 'For information only. The year reads N/A, not ₱0.00.',
    },
    {
        kind: 'unreadable_label',
        family: 'reading',
        title: 'Row Label Too Long',
        plain: 'A row label is too long to keep as evidence, so the row was not recorded.',
        checks: 'A row label must fit the evidence kept for a reviewer.',
        example: 'A damaged PDF that runs a whole page of text into one row.',
        effect: 'The row is held back. A reviewer reads the amounts from the page.',
    },
    {
        kind: 'unsupported_units',
        family: 'reading',
        title: 'Amounts in Another Unit',
        plain: 'The table states its amounts in thousands, millions or another unit, so nothing was recorded from it.',
        checks: 'Amounts must be in pesos. No conversion is ever assumed.',
        example: 'A table headed "in thousands of pesos".',
        effect: 'The rows are held back until a reviewer enters the amounts in pesos.',
    },
    {
        kind: 'unsupported_fund_scope',
        family: 'reading',
        title: 'Single Fund Only',
        plain: 'The table covers one fund, not all funds together, so nothing was recorded from it.',
        checks: 'The table must cover all funds combined.',
        example: 'A table headed "General Fund".',
        effect: 'The rows are held back until a reviewer confirms their scope.',
    },
    {
        kind: 'engine_failed',
        family: 'reading',
        title: 'PDF Reader Failed',
        plain: 'One of the two ways of reading the PDF failed, so the other one was used.',
        checks: 'Both PDF readers must open the report.',
        example: 'A PDF whose text one reader cannot open.',
        effect: 'The report is not signed off automatically.',
    },
    {
        kind: 'digits_unconfirmed',
        family: 'reading',
        title: 'Amounts Not Confirmed',
        plain: 'The second reading of the PDF could not be done, so no amount was confirmed twice.',
        checks: 'Every amount is read by two independent PDF readers.',
        example: 'A PDF that the second reader cannot open.',
        effect: 'The report is not signed off automatically. A reviewer confirms each amount on the page.',
    },
    {
        kind: 'checksum_mismatch',
        family: 'reading',
        title: 'File Changed',
        plain: 'The file is not the one on record, so nothing was recorded from it.',
        checks: 'Each committed report must match the checksum in the source register.',
        example: 'A report replaced on disk after it was registered.',
        effect: 'No figures are recorded until the file on record is restored or registered again.',
    },
    {
        kind: 'parser_failed',
        family: 'reading',
        title: 'Reading Stopped',
        plain: 'Reading this report stopped with an error, so nothing was recorded from it.',
        checks: 'Every committed report must be read to the end.',
        example: 'A PDF that breaks the reader partway through.',
        effect: 'No figures are recorded. A reviewer enters the amounts from the page.',
    },
    {
        kind: 'no_text_layer',
        family: 'reading',
        title: 'Scanned Copy',
        plain: 'The PDF holds only pictures of pages, with no text to read.',
        checks: 'The report must carry text, not only scanned images.',
        example: 'A scanned copy of an Executive Summary.',
        effect: 'An upload is not accepted. A committed report waits for a reviewer to enter the amounts.',
    },
    {
        kind: 'not_coa_report',
        family: 'reading',
        title: 'Not a COA Report',
        plain: 'The file does not read as a Commission on Audit report.',
        checks: 'Some page must carry the wording of a COA report.',
        example: 'A letter or a budget document uploaded by mistake.',
        effect: 'The upload is not accepted and nothing from it is kept.',
    },
    {
        kind: 'wrong_document_kind',
        family: 'reading',
        title: 'Not an Executive Summary',
        plain: 'The file is a different COA document or the full audit report, not its Executive Summary.',
        checks: 'An Executive Summary is at most 35 pages and names itself on its first pages.',
        example: 'A full Annual Audit Report of over a hundred pages.',
        effect: 'The upload is not accepted and nothing from it is kept.',
    },
    {
        kind: 'encrypted_pdf',
        family: 'reading',
        title: 'Password Protected',
        plain: 'The PDF opens only with a password, so it could not be read.',
        checks: 'The report must open without a password.',
        example: 'A PDF saved with an opening password.',
        effect: 'The upload is not accepted. Upload a copy that opens without a password.',
    },
    {
        kind: 'duplicate_document_elsewhere',
        family: 'reading',
        title: 'Already on Record Elsewhere',
        plain: 'The same file is already on record for another municipality or year.',
        checks: 'The same file can be the source of one municipality and year only.',
        example: "Uploading Tuguegarao City's 2024 report as its 2025 report.",
        effect: "The upload is not accepted. Upload the right year's report instead.",
    },
];

const BY_KIND = new Map(FINDINGS.map((entry) => [entry.kind, entry]));

/** Refusals that keep a file out entirely, so Report Differences never shows them; its guide lists them only when opened at one. */
export const UPLOAD_REFUSALS: readonly string[] = [
    'not_coa_report',
    'wrong_document_kind',
    'encrypted_pdf',
    'duplicate_document_elsewhere',
];

export function findingEntry(kind: string): FindingEntry | undefined {
    return BY_KIND.get(kind);
}

/** The everyday sentence for a finding, or null for a kind the guide does not list. */
export function plainFinding(kind: string): string | null {
    return BY_KIND.get(kind)?.plain ?? null;
}

export function kindLabel(kind: string): string {
    return (
        BY_KIND.get(kind)?.title ??
        kind
            .replace(/_/g, ' ')
            .replace(/\b\w/g, (letter) => letter.toUpperCase())
    );
}
