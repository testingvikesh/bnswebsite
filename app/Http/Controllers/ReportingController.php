<?php

namespace App\Http\Controllers;

use App\Mail\RefundOtpMail;
use App\Models\AdmissionPayment;
use App\Models\ContactInquiry;
use App\Models\MembershipUpload;
use App\Models\SessionAttendance;
use App\Models\User;
use App\Services\IciciPaymentGatewayService;
use App\Services\OutboundMailer;
use App\Support\ColoredXlsx;
use App\Support\CrmLeadStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportingController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        if (Auth::check()) {
            $this->ensureReportingAccess();

            return $this->dashboard($request);
        }

        return view('reporting.login');
    }

    public function login(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('reporting.index');
        }

        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required'],
        ]);

        $remember = $request->boolean('remember');
        $login = trim($credentials['username']);

        $user = User::query()
            ->where('email', $login)
            ->orWhere('name', $login)
            ->first();

        if (! $user) {
            return back()
                ->withInput($request->only('username', 'remember'))
                ->withErrors(['username' => 'These credentials do not match our records.']);
        }

        if (! $this->isBcryptHash($this->storedPassword($user))) {
            if (hash_equals($this->storedPassword($user), $credentials['password'])) {
                if (! $user->isSopAdmin()) {
                    return back()
                        ->withInput($request->only('username', 'remember'))
                        ->withErrors(['username' => 'You do not have permission to access reporting.']);
                }

                $user->password = $credentials['password'];
                $user->save();
                Auth::login($user, $remember);
                $request->session()->regenerate();

                return redirect()->intended(route('reporting.index'));
            }

            return back()
                ->withInput($request->only('username', 'remember'))
                ->withErrors(['username' => 'These credentials do not match our records.']);
        }

        if (! Auth::attempt(['email' => $user->email, 'password' => $credentials['password']], $remember)) {
            return back()
                ->withInput($request->only('username', 'remember'))
                ->withErrors(['username' => 'These credentials do not match our records.']);
        }

        $request->session()->regenerate();

        if (! Auth::user()?->isSopAdmin()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()
                ->withInput($request->only('username', 'remember'))
                ->withErrors(['username' => 'You do not have permission to access reporting.']);
        }

        return redirect()->intended(route('reporting.index'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('reporting.index')
            ->with('status', 'You have been logged out successfully.');
    }

    public function show(ContactInquiry $inquiry): View
    {
        $this->ensureReportingAccess();

        return view('reporting.show', [
            'inquiry' => $inquiry,
            'formSourceLabel' => $inquiry->formSourceLabel(),
        ]);
    }

    public function payments(Request $request): View
    {
        $this->ensureReportingAccess();

        $filters = $this->paymentFiltersFromRequest($request);
        $payments = $this->filteredSuccessfulPayments($filters);
        $allSuccessful = AdmissionPayment::query()
            ->with('payable')
            ->where('status', AdmissionPayment::STATUS_SUCCESS)
            ->latest('paid_at')
            ->get()
            ->map(fn (AdmissionPayment $payment) => $this->decoratePayment($payment));

        $programSummary = $allSuccessful
            ->groupBy('display_program')
            ->map(fn (Collection $rows, string $program) => [
                'program' => $program,
                'count' => $rows->count(),
                'amount' => $rows->sum(fn (AdmissionPayment $payment) => (float) $payment->amount),
                'refund_count' => $rows->filter(fn (AdmissionPayment $payment) => $payment->isRefunded())->count(),
                'refund_amount' => $rows->sum(fn (AdmissionPayment $payment) => $payment->isRefunded() ? (float) $payment->refund_amount : 0),
            ])
            ->sortByDesc('amount')
            ->values();

        $refunds = $allSuccessful
            ->filter(fn (AdmissionPayment $payment) => filled($payment->refund_status) || (float) ($payment->refund_amount ?? 0) > 0)
            ->sortByDesc(fn (AdmissionPayment $payment) => $payment->refunded_at?->timestamp ?? 0)
            ->values();

        $dateChips = $this->introSessionPaymentChips($allSuccessful);

        $membershipsByReg = $this->membershipsByRegistration(
            $payments->pluck('registration_number')->filter()->unique()->values()->all()
        );

        return view('reporting.payments', [
            'payments' => $payments,
            'programSummary' => $programSummary,
            'refunds' => $refunds,
            'creditNoteNumbers' => $this->gstCreditNoteNumbers(),
            'dateChips' => $dateChips,
            'paidDate' => $filters['paid_date'],
            'sessionFilter' => $filters['session'],
            'membershipsByReg' => $membershipsByReg,
            'canManageRefunds' => (bool) Auth::user()?->isBnsVerifier(),
            'defaultRefundAmount' => (float) config('pay_now.scholarship_amount', 3160),
            'programOptions' => $allSuccessful->pluck('display_program')->filter()->unique()->sort()->values(),
            'search' => $filters['search'],
            'programFilter' => $filters['program'],
            'paymentModeFilter' => $filters['payment_mode'],
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'stats' => [
                'total' => $allSuccessful->count(),
                'amount' => $allSuccessful->sum(fn (AdmissionPayment $payment) => (float) $payment->amount),
                'today' => $allSuccessful->filter(
                    fn (AdmissionPayment $payment) => $payment->paid_at?->isToday()
                )->count(),
                'programs' => $allSuccessful->pluck('display_program')->filter()->unique()->count(),
                'filtered' => $payments->count(),
                'filtered_amount' => $payments->sum(fn (AdmissionPayment $payment) => (float) $payment->amount),
                'refund_count' => $refunds->filter(fn (AdmissionPayment $payment) => $payment->isRefunded())->count(),
                'refund_amount' => $refunds->sum(fn (AdmissionPayment $payment) => $payment->isRefunded() ? (float) $payment->refund_amount : 0),
                'refund_pending' => $refunds->filter(fn (AdmissionPayment $payment) => $payment->refund_status === AdmissionPayment::REFUND_STATUS_PENDING)->count(),
                'refund_failed' => $refunds->filter(fn (AdmissionPayment $payment) => $payment->refund_status === AdmissionPayment::REFUND_STATUS_FAILED)->count(),
            ],
        ]);
    }

    public function exportPayments(Request $request): StreamedResponse
    {
        $this->ensureReportingAccess();

        $filters = $this->paymentFiltersFromRequest($request);
        $payments = $this->filteredSuccessfulPayments($filters)
            ->sortBy(fn (AdmissionPayment $payment) => sprintf(
                '%010d-%010d',
                $payment->paid_at?->timestamp ?? $payment->created_at?->timestamp ?? 0,
                $payment->id
            ))
            ->values();
        $invoiceNumbers = $this->gstInvoiceNumbers();
        $inquiries = ContactInquiry::query()
            ->whereIn('registration_number', $payments->pluck('registration_number')->filter()->unique()->values())
            ->get()
            ->keyBy('registration_number');
        $filename = 'bns-gst-invoices-'.now()->format('Ymd-His').'.xlsx';
        $columns = ['Sr', 'Invoice No', 'Date', 'Member', 'GSTIN', 'PAN', 'Legal Name', 'Business', 'Place of Supply', 'State', 'City', 'Phone', 'Email', 'HSN/SAC', 'Taxable', 'CGST', 'SGST', 'IGST', 'GST Total', 'Invoice Total', 'Tax Split', 'Payment ID', 'Admission Payment ID'];

        $filterBits = array_filter([
            $filters['search'] !== '' ? 'Search: '.$filters['search'] : null,
            $filters['program'] !== '' ? 'Program: '.$filters['program'] : null,
            $filters['payment_mode'] !== '' ? 'Mode: '.$filters['payment_mode'] : null,
            $filters['date_from'] !== '' ? 'From: '.$filters['date_from'] : null,
            $filters['date_to'] !== '' ? 'To: '.$filters['date_to'] : null,
            $filters['paid_date'] !== '' ? 'Session date: '.$filters['paid_date'] : null,
        ]);
        $filterLabel = $filterBits === [] ? 'All dates' : implode(' · ', $filterBits);
        $taxableTotal = 0.0;
        $gstTotal = 0.0;
        $invoiceTotal = 0.0;
        $generatedAt = now('Asia/Kolkata')->format('d M Y, h:i A');
        $count = $payments->count();
        $lastDataRow = 6 + $count;
        $footerRow = $lastDataRow + 2;
        $builtRows = [];

        foreach ($payments as $index => $payment) {
            $profile = $this->gstInvoiceProfile($payment, $inquiries);
            $amount = (float) $payment->amount;
            $tax = $this->gstTaxSplit($amount, $profile['state']);
            $taxableTotal += $tax['taxable'];
            $gstTotal += $tax['gst'];
            $invoiceTotal += $amount;
            $paidOn = ($payment->paid_at ?? $payment->created_at)?->timezone('Asia/Kolkata')->format('d M Y') ?? '';
            $year = ($payment->paid_at ?? $payment->created_at)?->timezone('Asia/Kolkata')->format('Y') ?? now('Asia/Kolkata')->format('Y');
            $invoiceNo = $invoiceNumbers[$payment->id] ?? sprintf('BNS/GST/%s/%04d', $year, $index + 1);
            $phone = preg_replace('/\s+/', '', (string) ($payment->customer_mobile ?: '')) ?: '';
            $rowNumber = $index + 7;
            $zebra = $index % 2 === 1;
            $text = $zebra ? 8 : 7;
            $bold = $zebra ? 14 : 13;
            $sr = $zebra ? 10 : 9;
            $money = $zebra ? 12 : 11;
            $moneyText = fn (float $value): string => number_format($value, 2, '.', '');

            $builtRows[] = $this->xlsxOpenRow($rowNumber, 18)
                .$this->xlsxNumberCell('A'.$rowNumber, (string) ($index + 1), $sr)
                .$this->xlsxTextCell('B'.$rowNumber, $invoiceNo, $bold)
                .$this->xlsxTextCell('C'.$rowNumber, $paidOn, $text)
                .$this->xlsxTextCell('D'.$rowNumber, (string) ($payment->customer_name ?: ''), $text)
                .$this->xlsxTextCell('E'.$rowNumber, $profile['gstin'], $text)
                .$this->xlsxTextCell('F'.$rowNumber, $profile['pan'], $text)
                .$this->xlsxTextCell('G'.$rowNumber, $profile['legal_name'], $text)
                .$this->xlsxTextCell('H'.$rowNumber, $profile['business'], $text)
                .$this->xlsxTextCell('I'.$rowNumber, $profile['state'], $text)
                .$this->xlsxTextCell('J'.$rowNumber, $profile['state'], $text)
                .$this->xlsxTextCell('K'.$rowNumber, $profile['city'], $text)
                .$this->xlsxTextCell('L'.$rowNumber, $phone, $text)
                .$this->xlsxTextCell('M'.$rowNumber, (string) ($payment->customer_email ?: ''), $text)
                .$this->xlsxTextCell('N'.$rowNumber, '999293', $text)
                .$this->xlsxNumberCell('O'.$rowNumber, $moneyText($tax['taxable']), $money)
                .$this->xlsxNumberCell('P'.$rowNumber, $moneyText($tax['cgst']), $money)
                .$this->xlsxNumberCell('Q'.$rowNumber, $moneyText($tax['sgst']), $money)
                .$this->xlsxNumberCell('R'.$rowNumber, $moneyText($tax['igst']), $money)
                .$this->xlsxNumberCell('S'.$rowNumber, $moneyText($tax['gst']), $money)
                .$this->xlsxNumberCell('T'.$rowNumber, $moneyText($amount), $money)
                .$this->xlsxTextCell('U'.$rowNumber, $tax['split'], $text)
                .$this->xlsxTextCell('V'.$rowNumber, (string) ($payment->payment_id ?: ''), $text)
                .$this->xlsxNumberCell('W'.$rowNumber, (string) $payment->id, $text)
                .'</row>';
        }

        $rows = [
            $this->xlsxOpenRow(1, 26).$this->xlsxTextCell('A1', 'Business Navachar School', 1).'</row>',
            $this->xlsxOpenRow(2, 20).$this->xlsxTextCell('A2', 'GST Invoices Excel Report  ·  '.$filterLabel, 2).'</row>',
            $this->xlsxOpenRow(3, 18).$this->xlsxTextCell('A3', number_format($count).' invoices  ·  Generated '.$generatedAt, 3).'</row>',
            $this->xlsxOpenRow(4, 36)
                .$this->xlsxTextCell('A4', "Invoices\n".number_format($count), 4)
                .$this->xlsxTextCell('F4', "Taxable\n₹".number_format($taxableTotal, 2), 4)
                .$this->xlsxTextCell('K4', "GST Amount\n₹".number_format($gstTotal, 2), 4)
                .$this->xlsxTextCell('Q4', "Invoice Total\n₹".number_format($invoiceTotal, 2), 5)
                .'</row>',
            $this->xlsxOpenRow(5, 8).$this->xlsxTextCell('A5', '', 16).'</row>',
            $this->xlsxTextRow(6, $columns, 6, 22),
            ...$builtRows,
        ];

        $rows[] = $this->xlsxOpenRow($footerRow, 18)
            .$this->xlsxTextCell('A'.$footerRow, 'Generated from BNS GST Invoices  ·  businessnavacharschool.com', 15)
            .'</row>';

        $merges = [
            'A1:W1', 'A2:W2', 'A3:W3',
            'A4:E4', 'F4:J4', 'K4:P4', 'Q4:W4',
            'A5:W5',
            'A'.$footerRow.':W'.$footerRow,
        ];
        $path = $this->writePaymentsXlsx(implode('', $rows), 'A6:W'.$lastDataRow, $merges, 'A1:W'.$footerRow);

        return response()->streamDownload(function () use ($path) {
            readfile($path);
            @unlink($path);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function exportAdmissionMembers(Request $request)
    {
        $this->ensureReportingAccess();

        $filters = $this->paymentFiltersFromRequest($request);
        $payments = $this->filteredSuccessfulPayments($filters)
            ->sortByDesc(fn (AdmissionPayment $payment) => $payment->paid_at?->timestamp ?? $payment->id)
            ->values();

        $inquiries = ContactInquiry::query()
            ->whereIn(
                'registration_number',
                $payments->pluck('registration_number')->filter()->unique()->values()
            )
            ->get()
            ->keyBy('registration_number');

        $filterBits = array_filter([
            $filters['search'] !== '' ? 'Search: '.$filters['search'] : null,
            $filters['program'] !== '' ? 'Program: '.$filters['program'] : null,
            $filters['payment_mode'] !== '' ? 'Mode: '.$filters['payment_mode'] : null,
            $filters['date_from'] !== '' ? 'From: '.$filters['date_from'] : null,
            $filters['date_to'] !== '' ? 'To: '.$filters['date_to'] : null,
            $filters['paid_date'] !== '' ? 'Session date: '.$filters['paid_date'] : null,
        ]);
        $filterLabel = $filterBits === [] ? 'All successful admissions' : implode(' · ', $filterBits);
        $generatedAt = now('Asia/Kolkata')->format('d M Y, h:i A');
        $totalAmount = $payments->sum(fn (AdmissionPayment $payment) => (float) $payment->amount);

        $xlsx = new ColoredXlsx();
        $c = fn (string $value, int $style = 0) => $xlsx->cell($value, $style);
        $colCount = 16;
        $lastCol = 'P';
        $pad = function (array $cells) use ($c, $colCount): array {
            while (count($cells) < $colCount) {
                $cells[] = $c('');
            }

            return $cells;
        };

        $sheet = [
            $pad([$c('Business Navachar School (BNS)', ColoredXlsx::S_BRAND)]),
            $pad([$c('Admission Confirm · Member & Business Export', ColoredXlsx::S_SUBTITLE)]),
            $pad([$c($filterLabel.' · Generated '.$generatedAt.' (IST)', ColoredXlsx::S_META)]),
            $pad([
                $c('Members', ColoredXlsx::S_STAT_LABEL),
                $c('Total Collected', ColoredXlsx::S_STAT_LABEL),
                $c('Programs', ColoredXlsx::S_STAT_LABEL),
                $c('Export focus', ColoredXlsx::S_STAT_LABEL),
            ]),
            $pad([
                $c((string) number_format($payments->count()), ColoredXlsx::S_STAT_VALUE),
                $c('₹'.number_format($totalAmount, 2), ColoredXlsx::S_STAT_VALUE),
                $c((string) number_format($payments->pluck('display_program')->filter()->unique()->count()), ColoredXlsx::S_STAT_VALUE),
                $c('Name · Mobile · Email · Business full details', ColoredXlsx::S_META),
            ]),
        ];

        $headers = [
            'Sr. No.',
            'Member Name',
            'Mobile',
            'Email',
            'Organization / Business',
            'Occupation',
            'Business Profession',
            'Business Category',
            'Products / Services',
            'Address',
            'City',
            'State',
            'PIN',
            'GSTIN',
            'Program',
            'Reg. No.',
        ];
        $sheet[] = array_map(fn (string $label) => $c($label, ColoredXlsx::S_HEAD), $headers);

        foreach ($payments as $index => $payment) {
            $inquiry = $this->inquiryForPayment($payment, $inquiries);
            $rowStyle = $index % 2 === 0 ? ColoredXlsx::S_ROW_PAID : ColoredXlsx::S_META;
            $textStyle = $index % 2 === 0 ? ColoredXlsx::S_TEXT_PAID : ColoredXlsx::S_TEXT;
            $name = trim((string) ($payment->customer_name ?: ($inquiry?->full_name ?? '')));
            $mobile = trim((string) ($payment->customer_mobile ?: ($inquiry?->mobile ?? '')));
            $email = trim((string) ($payment->customer_email ?: ($inquiry?->email ?? '')));
            $business = $this->businessDetailsForInquiry($inquiry, $payment);

            $sheet[] = [
                $c((string) ($index + 1), $rowStyle),
                $c($name !== '' ? $name : '—', $rowStyle),
                $c($mobile !== '' ? $mobile : '—', $textStyle),
                $c($email !== '' ? $email : '—', $rowStyle),
                $c($business['organization'], $rowStyle),
                $c($business['occupation'], $rowStyle),
                $c($business['profession'], $rowStyle),
                $c($business['category'], $rowStyle),
                $c($business['products'], $rowStyle),
                $c($business['address'], $rowStyle),
                $c($business['city'], $rowStyle),
                $c($business['state'], $rowStyle),
                $c($business['pin'], $textStyle),
                $c($business['gstin'], $textStyle),
                $c((string) ($payment->display_program ?: ($inquiry?->interested_program ?? '—')), $rowStyle),
                $c((string) ($payment->registration_number ?: ($inquiry?->registration_number ?? '—')), $textStyle),
            ];
        }

        if ($payments->isEmpty()) {
            $sheet[] = $pad([$c('No admission confirm records found for these filters.', ColoredXlsx::S_META)]);
        }

        $binary = $xlsx->build(
            'Admission Members',
            $sheet,
            [
                'A1:'.$lastCol.'1',
                'A2:'.$lastCol.'2',
                'A3:'.$lastCol.'3',
                'D4:'.$lastCol.'4',
                'D5:'.$lastCol.'5',
            ],
            [
                1 => 8, 2 => 28, 3 => 16, 4 => 28, 5 => 26, 6 => 18, 7 => 22, 8 => 22,
                9 => 28, 10 => 30, 11 => 14, 12 => 16, 13 => 10, 14 => 16, 15 => 24, 16 => 20,
            ]
        );

        $filename = 'bns-admission-members-'.now()->format('Ymd-His').'.xlsx';

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'max-age=0, no-cache, must-revalidate',
            'Pragma' => 'public',
        ]);
    }

    public function exportCreditNotes(Request $request): StreamedResponse
    {
        $this->ensureReportingAccess();

        $filters = $this->paymentFiltersFromRequest($request);
        $payments = $this->filteredSuccessfulPayments($filters)
            ->filter(fn (AdmissionPayment $payment) => $payment->isRefunded())
            ->sortBy(fn (AdmissionPayment $payment) => sprintf(
                '%010d-%010d',
                $payment->refunded_at?->timestamp ?? $payment->paid_at?->timestamp ?? 0,
                $payment->id
            ))
            ->values();
        $creditNoteNumbers = $this->gstCreditNoteNumbers();
        $invoiceNumbers = $this->gstInvoiceNumbers();
        $inquiries = ContactInquiry::query()
            ->whereIn('registration_number', $payments->pluck('registration_number')->filter()->unique()->values())
            ->get()
            ->keyBy('registration_number');
        $filename = 'bns-credit-notes-'.now()->format('Ymd-His').'.xlsx';
        $columns = [
            'Sr', 'Credit Note No', 'Date', 'Member', 'GSTIN', 'PAN', 'Legal Name', 'Business',
            'Place of Supply', 'State', 'City', 'Phone', 'Email', 'HSN/SAC',
            'Taxable', 'CGST', 'SGST', 'IGST', 'GST Total', 'Credit Note Total', 'Tax Split',
            'Original Invoice No', 'Reference No', 'Payment ID', 'Admission Payment ID',
        ];

        $filterBits = array_filter([
            $filters['search'] !== '' ? 'Search: '.$filters['search'] : null,
            $filters['program'] !== '' ? 'Program: '.$filters['program'] : null,
            $filters['payment_mode'] !== '' ? 'Mode: '.$filters['payment_mode'] : null,
            $filters['date_from'] !== '' ? 'From: '.$filters['date_from'] : null,
            $filters['date_to'] !== '' ? 'To: '.$filters['date_to'] : null,
            $filters['paid_date'] !== '' ? 'Session date: '.$filters['paid_date'] : null,
        ]);
        $filterLabel = $filterBits === [] ? 'All refunds' : implode(' · ', $filterBits);
        $taxableTotal = 0.0;
        $gstTotal = 0.0;
        $creditTotal = 0.0;
        $generatedAt = now('Asia/Kolkata')->format('d M Y, h:i A');
        $count = $payments->count();
        $lastDataRow = 6 + max($count, 1);
        $footerRow = $lastDataRow + 2;
        $builtRows = [];

        foreach ($payments as $index => $payment) {
            $profile = $this->gstInvoiceProfile($payment, $inquiries);
            $amount = (float) ($payment->refund_amount ?: $payment->amount);
            $tax = $this->gstTaxSplit($amount, $profile['state']);
            $taxableTotal += $tax['taxable'];
            $gstTotal += $tax['gst'];
            $creditTotal += $amount;
            $refundedOn = ($payment->refunded_at ?? $payment->paid_at ?? $payment->created_at)?->timezone('Asia/Kolkata')->format('d M Y') ?? '';
            $year = ($payment->refunded_at ?? $payment->paid_at ?? $payment->created_at)?->timezone('Asia/Kolkata')->format('Y') ?? now('Asia/Kolkata')->format('Y');
            $creditNoteNo = $creditNoteNumbers[$payment->id] ?? sprintf('BNS/CN/%s/%04d', $year, $index + 1);
            $invoiceNo = $invoiceNumbers[$payment->id] ?? '';
            $referenceNo = trim((string) ($payment->refund_merchant_txn_no ?: ''));
            $phone = preg_replace('/\s+/', '', (string) ($payment->customer_mobile ?: '')) ?: '';
            $rowNumber = $index + 7;
            $zebra = $index % 2 === 1;
            $text = $zebra ? 8 : 7;
            $bold = $zebra ? 14 : 13;
            $sr = $zebra ? 10 : 9;
            $money = $zebra ? 12 : 11;
            $moneyText = fn (float $value): string => number_format($value, 2, '.', '');

            $builtRows[] = $this->xlsxOpenRow($rowNumber, 18)
                .$this->xlsxNumberCell('A'.$rowNumber, (string) ($index + 1), $sr)
                .$this->xlsxTextCell('B'.$rowNumber, $creditNoteNo, $bold)
                .$this->xlsxTextCell('C'.$rowNumber, $refundedOn, $text)
                .$this->xlsxTextCell('D'.$rowNumber, (string) ($payment->customer_name ?: ''), $text)
                .$this->xlsxTextCell('E'.$rowNumber, $profile['gstin'], $text)
                .$this->xlsxTextCell('F'.$rowNumber, $profile['pan'], $text)
                .$this->xlsxTextCell('G'.$rowNumber, $profile['legal_name'], $text)
                .$this->xlsxTextCell('H'.$rowNumber, $profile['business'], $text)
                .$this->xlsxTextCell('I'.$rowNumber, $profile['state'], $text)
                .$this->xlsxTextCell('J'.$rowNumber, $profile['state'], $text)
                .$this->xlsxTextCell('K'.$rowNumber, $profile['city'], $text)
                .$this->xlsxTextCell('L'.$rowNumber, $phone, $text)
                .$this->xlsxTextCell('M'.$rowNumber, (string) ($payment->customer_email ?: ''), $text)
                .$this->xlsxTextCell('N'.$rowNumber, '999293', $text)
                .$this->xlsxNumberCell('O'.$rowNumber, $moneyText($tax['taxable']), $money)
                .$this->xlsxNumberCell('P'.$rowNumber, $moneyText($tax['cgst']), $money)
                .$this->xlsxNumberCell('Q'.$rowNumber, $moneyText($tax['sgst']), $money)
                .$this->xlsxNumberCell('R'.$rowNumber, $moneyText($tax['igst']), $money)
                .$this->xlsxNumberCell('S'.$rowNumber, $moneyText($tax['gst']), $money)
                .$this->xlsxNumberCell('T'.$rowNumber, $moneyText($amount), $money)
                .$this->xlsxTextCell('U'.$rowNumber, $tax['split'], $text)
                .$this->xlsxTextCell('V'.$rowNumber, $invoiceNo, $bold)
                .$this->xlsxTextCell('W'.$rowNumber, $referenceNo, $text)
                .$this->xlsxTextCell('X'.$rowNumber, (string) ($payment->payment_id ?: ''), $text)
                .$this->xlsxNumberCell('Y'.$rowNumber, (string) $payment->id, $text)
                .'</row>';
        }

        if ($builtRows === []) {
            $builtRows[] = $this->xlsxOpenRow(7, 18)
                .$this->xlsxTextCell('A7', 'No successful refunds found for these filters.', 7)
                .'</row>';
        }

        $rows = [
            $this->xlsxOpenRow(1, 26).$this->xlsxTextCell('A1', 'Business Navachar School', 1).'</row>',
            $this->xlsxOpenRow(2, 20).$this->xlsxTextCell('A2', 'GST Credit Notes Excel Report  ·  '.$filterLabel, 2).'</row>',
            $this->xlsxOpenRow(3, 18).$this->xlsxTextCell('A3', number_format($count).' credit notes  ·  Generated '.$generatedAt, 3).'</row>',
            $this->xlsxOpenRow(4, 36)
                .$this->xlsxTextCell('A4', "Credit Notes\n".number_format($count), 4)
                .$this->xlsxTextCell('F4', "Taxable\n₹".number_format($taxableTotal, 2), 4)
                .$this->xlsxTextCell('K4', "GST Amount\n₹".number_format($gstTotal, 2), 4)
                .$this->xlsxTextCell('Q4', "Credit Note Total\n₹".number_format($creditTotal, 2), 5)
                .'</row>',
            $this->xlsxOpenRow(5, 8).$this->xlsxTextCell('A5', '', 16).'</row>',
            $this->xlsxTextRow(6, $columns, 6, 22),
            ...$builtRows,
        ];

        $rows[] = $this->xlsxOpenRow($footerRow, 18)
            .$this->xlsxTextCell('A'.$footerRow, 'Generated from BNS GST Credit Notes  ·  businessnavacharschool.com', 15)
            .'</row>';

        $merges = [
            'A1:Y1', 'A2:Y2', 'A3:Y3',
            'A4:E4', 'F4:J4', 'K4:P4', 'Q4:Y4',
            'A5:Y5',
            'A'.$footerRow.':Y'.$footerRow,
        ];
        if ($count < 1) {
            $merges[] = 'A7:Y7';
        }
        $path = $this->writePaymentsXlsx(
            implode('', $rows),
            'A6:Y'.$lastDataRow,
            $merges,
            'A1:Y'.$footerRow,
            'Credit Notes'
        );

        return response()->streamDownload(function () use ($path) {
            readfile($path);
            @unlink($path);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function membership(Request $request): View
    {
        $this->ensureReportingAccess();

        $filters = $this->membershipFiltersFromRequest($request);
        $uploads = $this->filteredMembershipUploads($filters);
        $paymentsByReg = $this->successfulPaymentsByRegistration(
            $uploads->pluck('registration_number')->filter()->unique()->values()->all()
        );

        return view('reporting.membership', [
            'uploads' => $uploads,
            'paymentsByReg' => $paymentsByReg,
            'search' => $filters['search'],
            'statusFilter' => $filters['status'],
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'statusOptions' => MembershipUpload::statusOptions(),
            'canManageBnsVerify' => (bool) Auth::user()?->isBnsVerifier(),
            'defaultRefundAmount' => (float) config('pay_now.scholarship_amount', 3160),
            'stats' => [
                'total' => MembershipUpload::query()->count(),
                'pending' => MembershipUpload::query()->where('status', MembershipUpload::STATUS_PENDING)->count(),
                'trustee_verified' => MembershipUpload::query()->where('status', MembershipUpload::STATUS_TRUSTEE_VERIFIED)->count(),
                'verified' => MembershipUpload::query()->where('status', MembershipUpload::STATUS_VERIFIED)->count(),
                'rejected' => MembershipUpload::query()->where('status', MembershipUpload::STATUS_REJECTED)->count(),
                'refunded' => MembershipUpload::query()->where('status', MembershipUpload::STATUS_REFUNDED)->count(),
                'filtered' => $uploads->count(),
            ],
        ]);
    }

    public function exportMembership(Request $request): View
    {
        $this->ensureReportingAccess();

        $filters = $this->membershipFiltersFromRequest($request);
        $uploads = $this->filteredMembershipUploads($filters);

        return view('reporting.membership-pdf', [
            'uploads' => $uploads,
            'filters' => $filters,
            'generatedAt' => now(),
            'stats' => [
                'total' => $uploads->count(),
                'pending' => $uploads->where('status', MembershipUpload::STATUS_PENDING)->count(),
                'trustee_verified' => $uploads->where('status', MembershipUpload::STATUS_TRUSTEE_VERIFIED)->count(),
                'verified' => $uploads->where('status', MembershipUpload::STATUS_VERIFIED)->count(),
                'rejected' => $uploads->where('status', MembershipUpload::STATUS_REJECTED)->count(),
                'refunded' => $uploads->where('status', MembershipUpload::STATUS_REFUNDED)->count(),
            ],
        ]);
    }

    public function trusteeVerifyMembership(Request $request, MembershipUpload $membershipUpload): RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! $membershipUpload->canTrusteeVerify()) {
            return back()->withErrors(['trustee' => 'This membership record is not awaiting trustee verification.']);
        }

        $validated = $request->validate([
            'trustee_action' => ['required', 'in:approved,rejected'],
            'trustee_remarks' => ['required', 'string', 'max:2000'],
        ]);

        $approved = $validated['trustee_action'] === MembershipUpload::STEP_APPROVED;

        $membershipUpload->update([
            'trustee_status' => $validated['trustee_action'],
            'trustee_remarks' => $validated['trustee_remarks'],
            'trustee_verified_by' => Auth::id(),
            'trustee_verified_at' => now(),
            'status' => $approved
                ? MembershipUpload::STATUS_TRUSTEE_VERIFIED
                : MembershipUpload::STATUS_REJECTED,
            'notes' => $validated['trustee_remarks'],
        ]);

        return back()->with(
            'status',
            $approved
                ? 'Trustee verification completed. Record is ready for BNS verification.'
                : 'Membership record rejected by trustee.'
        );
    }

    public function bnsVerifyMembership(Request $request, MembershipUpload $membershipUpload): RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can perform BNS verification.');
        }

        if (! $membershipUpload->canBnsVerify()) {
            return back()->withErrors(['bns' => 'BNS verification is available only after trustee approval.']);
        }

        $validated = $request->validate([
            'bns_action' => ['required', 'in:approved,rejected'],
            'bns_remarks' => ['required', 'string', 'max:2000'],
        ]);

        $status = $validated['bns_action'] === MembershipUpload::STEP_APPROVED
            ? MembershipUpload::STATUS_VERIFIED
            : MembershipUpload::STATUS_REJECTED;

        $membershipUpload->update([
            'bns_status' => $validated['bns_action'],
            'bns_remarks' => $validated['bns_remarks'],
            'bns_verified_by' => Auth::id(),
            'bns_verified_at' => now(),
            'status' => $status,
            'notes' => $validated['bns_remarks'],
        ]);

        $message = $validated['bns_action'] === MembershipUpload::STEP_APPROVED
            ? 'BNS verification completed successfully.'
            : 'Membership record rejected by BNS.';

        return back()->with('status', $message);
    }

    public function sendMembershipRefundOtp(Request $request, MembershipUpload $membershipUpload): JsonResponse|RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can process refunds.');
        }

        if (! $membershipUpload->canRefund()) {
            return $this->refundOtpResponse($request, false, 'Refund is available only after BNS verification is approved.', 422);
        }

        $payment = $membershipUpload->successfulPayment();
        if (! $payment) {
            return $this->refundOtpResponse($request, false, 'No successful payment was found for this membership registration.', 422);
        }

        if ($payment->isRefunded()) {
            return $this->refundOtpResponse($request, false, 'This payment has already been refunded. Use Check Refund Status.', 422);
        }

        $maxAmount = (float) $payment->amount;
        $validated = $request->validate([
            'refund_amount' => ['required', 'numeric', 'min:1', 'max:'.$maxAmount],
        ]);

        $refundAmount = number_format((float) $validated['refund_amount'], 2, '.', '');
        $otpLength = max(4, (int) config('reporting.refund_otp.length', 6));
        $ttlMinutes = max(1, (int) config('reporting.refund_otp.ttl_minutes', 10));
        $otpEmail = (string) config('reporting.refund_otp.email', 'mrupani2005@gmail.com');
        $otp = str_pad((string) random_int(0, (10 ** $otpLength) - 1), $otpLength, '0', STR_PAD_LEFT);

        Cache::put($this->refundOtpCacheKey($payment), [
            'hash' => Hash::make($otp),
            'amount' => $refundAmount,
            'attempts' => 0,
        ], now()->addMinutes($ttlMinutes));

        try {
            app(OutboundMailer::class)->send($otpEmail, new RefundOtpMail(
                $otp,
                (string) $membershipUpload->membership_name,
                (string) ($membershipUpload->membership_no ?: ''),
                (string) ($membershipUpload->registration_number ?: ''),
                (string) ($membershipUpload->mobile ?: ''),
                $refundAmount,
                $ttlMinutes,
            ));
        } catch (Throwable $exception) {
            Cache::forget($this->refundOtpCacheKey($payment));
            report($exception);
            Log::error('Refund OTP email failed', [
                'email' => $otpEmail,
                'membership_id' => $membershipUpload->id,
                'mailer' => config('mail.default'),
                'host' => config('mail.mailers.smtp.host'),
                'from' => config('mail.from.address'),
                'message' => $exception->getMessage(),
            ]);

            return $this->refundOtpResponse(
                $request,
                false,
                'Unable to send OTP to '.$otpEmail.'. '.$exception->getMessage(),
                500
            );
        }

        Log::info('Refund OTP email accepted by mailer', [
            'email' => $otpEmail,
            'membership_id' => $membershipUpload->id,
            'mailer' => config('mail.default'),
            'from' => config('mail.from.address'),
        ]);

        return $this->refundOtpResponse(
            $request,
            true,
            'OTP sent to '.$otpEmail.'. Enter the OTP to complete the refund.'
        );
    }

    public function refundMembershipPayment(Request $request, MembershipUpload $membershipUpload): RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can process refunds.');
        }

        if (! $membershipUpload->canRefund()) {
            return back()->withErrors(['refund' => 'Refund is available only after BNS verification is approved.']);
        }

        $payment = $membershipUpload->successfulPayment();
        if (! $payment) {
            return back()->withErrors(['refund' => 'No successful payment was found for this membership registration.']);
        }

        if ($payment->isRefunded()) {
            return back()->withErrors(['refund' => 'This payment has already been refunded.']);
        }

        $maxAmount = (float) $payment->amount;

        $validated = $request->validate([
            'refund_amount' => ['required', 'numeric', 'min:1', 'max:'.$maxAmount],
            'otp' => ['required', 'digits:'.max(4, (int) config('reporting.refund_otp.length', 6))],
        ]);

        $refundAmount = number_format((float) $validated['refund_amount'], 2, '.', '');
        $otpPayload = Cache::get($this->refundOtpCacheKey($payment));

        if (! is_array($otpPayload) || empty($otpPayload['hash'])) {
            return back()->withErrors(['refund' => 'OTP expired or not sent. Please click Send OTP again.']);
        }

        $attempts = (int) ($otpPayload['attempts'] ?? 0);
        if ($attempts >= 5) {
            Cache::forget($this->refundOtpCacheKey($payment));

            return back()->withErrors(['refund' => 'Too many invalid OTP attempts. Please request a new OTP.']);
        }

        if (! Hash::check((string) $validated['otp'], (string) $otpPayload['hash'])) {
            $otpPayload['attempts'] = $attempts + 1;
            Cache::put(
            $this->refundOtpCacheKey($payment),
                $otpPayload,
                now()->addMinutes(max(1, (int) config('reporting.refund_otp.ttl_minutes', 10)))
            );

            return back()->withErrors(['refund' => 'Invalid OTP. Please check the email and try again.']);
        }

        if (($otpPayload['amount'] ?? null) !== $refundAmount) {
            return back()->withErrors(['refund' => 'Refund amount changed after OTP was sent. Please send a new OTP.']);
        }

        Cache::forget($this->refundOtpCacheKey($payment));

        $refundTxnNo = AdmissionPayment::generateRefundMerchantTxnNo();

        try {
            $gateway = app(IciciPaymentGatewayService::class);
            $result = $gateway->refund($payment, $refundAmount, $refundTxnNo);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['refund' => $exception->getMessage()]);
        }

        $response = $result['response'] ?? [];
        $success = app(IciciPaymentGatewayService::class)->isRefundSuccess($response);

        $payment->update([
            'refund_merchant_txn_no' => $refundTxnNo,
            'refund_amount' => $refundAmount,
            'refund_status' => $success
                ? AdmissionPayment::REFUND_STATUS_SUCCESS
                : AdmissionPayment::REFUND_STATUS_FAILED,
            'refund_response_code' => (string) ($response['responseCode'] ?? ''),
            'refund_response_description' => (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? ''))),
            'refund_request' => $result['request'] ?? null,
            'refund_response' => $response,
            'refunded_at' => $success ? now() : null,
        ]);

        if ($success) {
            $membershipUpload->update([
                'status' => MembershipUpload::STATUS_REFUNDED,
                'bns_status' => MembershipUpload::STEP_REFUNDED,
                'notes' => trim(($membershipUpload->notes ? $membershipUpload->notes."\n" : '').'Refund of ₹'.$refundAmount.' processed.'),
            ]);

            return back()->with('status', 'Refund of ₹'.$refundAmount.' submitted successfully. Txn: '.$refundTxnNo);
        }

        $description = (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? 'Refund request failed.')));

        return back()->withErrors(['refund' => 'Refund failed: '.$description]);
    }

    public function checkMembershipRefundStatus(Request $request, MembershipUpload $membershipUpload): RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can check refund status.');
        }

        $payment = $membershipUpload->successfulPayment();
        if (! $payment || ! $payment->refund_merchant_txn_no) {
            return back()->withErrors(['refund' => 'No refund transaction was found to check status.']);
        }

        try {
            $gateway = app(IciciPaymentGatewayService::class);
            $result = $gateway->checkRefundStatus($payment);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['refund' => $exception->getMessage()]);
        }

        $response = $result['response'] ?? [];
        $success = app(IciciPaymentGatewayService::class)->isRefundSuccess($response)
            || app(IciciPaymentGatewayService::class)->isPaymentSuccess($response);

        $payment->update([
            'refund_status_response' => $response,
            'refund_response_code' => (string) ($response['responseCode'] ?? $payment->refund_response_code),
            'refund_response_description' => (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? $payment->refund_response_description))),
            'refund_status' => $success
                ? AdmissionPayment::REFUND_STATUS_SUCCESS
                : ($payment->refund_status ?: AdmissionPayment::REFUND_STATUS_PENDING),
            'refunded_at' => $success ? ($payment->refunded_at ?: now()) : $payment->refunded_at,
        ]);

        if ($success && $membershipUpload->status !== MembershipUpload::STATUS_REFUNDED) {
            $membershipUpload->update([
                'status' => MembershipUpload::STATUS_REFUNDED,
                'bns_status' => MembershipUpload::STEP_REFUNDED,
            ]);
        }

        $description = (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? 'Status checked.')));

        return back()->with(
            'status',
            'Refund status: '.($response['responseCode'] ?? '—').' — '.$description
        );
    }

    public function sendPaymentRefundOtp(Request $request, AdmissionPayment $payment): JsonResponse|RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can process refunds.');
        }

        if (! $payment->isPaid()) {
            return $this->refundOtpResponse($request, false, 'Refund is available only for a successful payment.', 422);
        }

        if ($payment->isRefunded()) {
            return $this->refundOtpResponse($request, false, 'This payment has already been refunded. Use Check Refund Status.', 422);
        }

        $maxAmount = (float) $payment->amount;
        $validated = $request->validate([
            'refund_amount' => ['required', 'numeric', 'min:1', 'max:'.$maxAmount],
        ]);

        $refundAmount = number_format((float) $validated['refund_amount'], 2, '.', '');
        $otpLength = max(4, (int) config('reporting.refund_otp.length', 6));
        $ttlMinutes = max(1, (int) config('reporting.refund_otp.ttl_minutes', 10));
        $otpEmail = (string) config('reporting.refund_otp.email', 'mrupani2005@gmail.com');
        $otp = str_pad((string) random_int(0, (10 ** $otpLength) - 1), $otpLength, '0', STR_PAD_LEFT);
        $membership = $this->membershipForPayment($payment);

        Cache::put($this->refundOtpCacheKey($payment), [
            'hash' => Hash::make($otp),
            'amount' => $refundAmount,
            'attempts' => 0,
        ], now()->addMinutes($ttlMinutes));

        try {
            app(OutboundMailer::class)->send($otpEmail, new RefundOtpMail(
                $otp,
                (string) ($membership?->membership_name ?: $payment->customer_name ?: 'Participant'),
                (string) ($membership?->membership_no ?: ''),
                (string) ($payment->registration_number ?: ''),
                (string) ($membership?->mobile ?: $payment->customer_mobile ?: ''),
                $refundAmount,
                $ttlMinutes,
            ));
        } catch (Throwable $exception) {
            Cache::forget($this->refundOtpCacheKey($payment));
            report($exception);
            Log::error('Payment refund OTP email failed', [
                'email' => $otpEmail,
                'payment_id' => $payment->id,
                'mailer' => config('mail.default'),
                'from' => config('mail.from.address'),
                'message' => $exception->getMessage(),
            ]);

            return $this->refundOtpResponse(
                $request,
                false,
                'Unable to send OTP to '.$otpEmail.'. '.$exception->getMessage(),
                500
            );
        }

        return $this->refundOtpResponse(
            $request,
            true,
            'OTP sent to '.$otpEmail.'. Enter the OTP to complete the refund.'
        );
    }

    public function refundPayment(Request $request, AdmissionPayment $payment): RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can process refunds.');
        }

        if (! $payment->isPaid()) {
            return back()->withErrors(['refund' => 'Refund is available only for a successful payment.']);
        }

        if ($payment->isRefunded()) {
            return back()->withErrors(['refund' => 'This payment has already been refunded.']);
        }

        $maxAmount = (float) $payment->amount;
        $validated = $request->validate([
            'refund_amount' => ['required', 'numeric', 'min:1', 'max:'.$maxAmount],
            'otp' => ['required', 'digits:'.max(4, (int) config('reporting.refund_otp.length', 6))],
        ]);

        $refundAmount = number_format((float) $validated['refund_amount'], 2, '.', '');
        $otpPayload = Cache::get($this->refundOtpCacheKey($payment));

        if (! is_array($otpPayload) || empty($otpPayload['hash'])) {
            return back()->withErrors(['refund' => 'OTP expired or not sent. Please click Send OTP again.']);
        }

        $attempts = (int) ($otpPayload['attempts'] ?? 0);
        if ($attempts >= 5) {
            Cache::forget($this->refundOtpCacheKey($payment));

            return back()->withErrors(['refund' => 'Too many invalid OTP attempts. Please request a new OTP.']);
        }

        if (! Hash::check((string) $validated['otp'], (string) $otpPayload['hash'])) {
            $otpPayload['attempts'] = $attempts + 1;
            Cache::put(
                $this->refundOtpCacheKey($payment),
                $otpPayload,
                now()->addMinutes(max(1, (int) config('reporting.refund_otp.ttl_minutes', 10)))
            );

            return back()->withErrors(['refund' => 'Invalid OTP. Please check the email and try again.']);
        }

        if (($otpPayload['amount'] ?? null) !== $refundAmount) {
            return back()->withErrors(['refund' => 'Refund amount changed after OTP was sent. Please send a new OTP.']);
        }

        Cache::forget($this->refundOtpCacheKey($payment));

        $refundTxnNo = AdmissionPayment::generateRefundMerchantTxnNo();

        try {
            $gateway = app(IciciPaymentGatewayService::class);
            $result = $gateway->refund($payment, $refundAmount, $refundTxnNo);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['refund' => $exception->getMessage()]);
        }

        $response = $result['response'] ?? [];
        $success = app(IciciPaymentGatewayService::class)->isRefundSuccess($response);

        $payment->update([
            'refund_merchant_txn_no' => $refundTxnNo,
            'refund_amount' => $refundAmount,
            'refund_status' => $success
                ? AdmissionPayment::REFUND_STATUS_SUCCESS
                : AdmissionPayment::REFUND_STATUS_FAILED,
            'refund_response_code' => (string) ($response['responseCode'] ?? ''),
            'refund_response_description' => (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? ''))),
            'refund_request' => $result['request'] ?? null,
            'refund_response' => $response,
            'refunded_at' => $success ? now() : null,
        ]);

        if ($success) {
            $membership = $this->membershipForPayment($payment);
            if ($membership && $membership->status !== MembershipUpload::STATUS_REFUNDED) {
                $membership->update([
                    'status' => MembershipUpload::STATUS_REFUNDED,
                    'bns_status' => MembershipUpload::STEP_REFUNDED,
                    'notes' => trim(($membership->notes ? $membership->notes."\n" : '').'Refund of ₹'.$refundAmount.' processed.'),
                ]);
            }

            return back()->with('status', 'Refund of ₹'.$refundAmount.' submitted successfully. Txn: '.$refundTxnNo);
        }

        $description = (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? 'Refund request failed.')));

        return back()->withErrors(['refund' => 'Refund failed: '.$description]);
    }

    public function checkPaymentRefundStatus(Request $request, AdmissionPayment $payment): RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! Auth::user()?->isBnsVerifier()) {
            abort(403, 'Only the BNS login can check refund status.');
        }

        if (! $payment->refund_merchant_txn_no) {
            return back()->withErrors(['refund' => 'No refund transaction was found to check status.']);
        }

        try {
            $gateway = app(IciciPaymentGatewayService::class);
            $result = $gateway->checkRefundStatus($payment);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['refund' => $exception->getMessage()]);
        }

        $response = $result['response'] ?? [];
        $success = app(IciciPaymentGatewayService::class)->isRefundSuccess($response)
            || app(IciciPaymentGatewayService::class)->isPaymentSuccess($response);

        $payment->update([
            'refund_status_response' => $response,
            'refund_response_code' => (string) ($response['responseCode'] ?? $payment->refund_response_code),
            'refund_response_description' => (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? $payment->refund_response_description))),
            'refund_status' => $success
                ? AdmissionPayment::REFUND_STATUS_SUCCESS
                : ($payment->refund_status ?: AdmissionPayment::REFUND_STATUS_PENDING),
            'refunded_at' => $success ? ($payment->refunded_at ?: now()) : $payment->refunded_at,
        ]);

        if ($success) {
            $membership = $this->membershipForPayment($payment);
            if ($membership && $membership->status !== MembershipUpload::STATUS_REFUNDED) {
                $membership->update([
                    'status' => MembershipUpload::STATUS_REFUNDED,
                    'bns_status' => MembershipUpload::STEP_REFUNDED,
                ]);
            }
        }

        $description = (string) ($response['responseDescription'] ?? ($response['respdescription'] ?? ($response['error'] ?? 'Status checked.')));

        return back()->with(
            'status',
            'Refund status: '.($response['responseCode'] ?? '—').' — '.$description
        );
    }

    public function attendance(Request $request): View|RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! bns_attendance_enabled()) {
            return redirect()->route('reporting.index');
        }

        $filters = $this->attendanceFiltersFromRequest($request);
        $rows = $this->filteredAttendances($filters);
        $session1Absent = $this->sessionAbsentRegistrations(1);

        return view('reporting.attendance', [
            'rows' => $rows,
            'search' => $filters['search'],
            'sessionFilter' => $filters['session'],
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'session1Absent' => $session1Absent['rows'],
            'allowedSessions' => bns_intro_session_allowed_numbers(),
            'stats' => array_merge($this->attendanceSessionCounts(), [
                'total' => SessionAttendance::query()->count(),
                'today' => SessionAttendance::query()->whereDate('attended_at', today())->count(),
                'session_1_registered' => $session1Absent['registered'],
                'session_1_attended' => $session1Absent['attended'],
                'session_1_absent' => $session1Absent['absent'],
                'filtered' => $rows->count(),
            ]),
        ]);
    }

    public function exportAttendance(Request $request): View|RedirectResponse
    {
        $this->ensureReportingAccess();

        if (! bns_attendance_enabled()) {
            return redirect()->route('reporting.index');
        }
        $filters = $this->attendanceFiltersFromRequest($request);
        $rows = $this->filteredAttendances($filters);

        return view('reporting.attendance-pdf', [
            'rows' => $rows,
            'filters' => $filters,
            'generatedAt' => now(),
            'allowedSessions' => bns_intro_session_allowed_numbers(),
            'stats' => array_merge($this->attendanceSessionCounts($rows), [
                'total' => $rows->count(),
            ]),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->ensureReportingAccess();

        $filters = $this->filtersFromRequest($request);
        $allMatching = $this->filteredSubmissions($filters);
        $sessionMap = bns_reporting_session_number_map();
        $grouped = $this->groupSubmissionsBySession($allMatching, $sessionMap);
        $activeSession = $this->activeSessionFromRequest($request);

        $exportRows = $grouped[$activeSession] ?? collect();

        $filename = 'bns-reporting-session-'.$activeSession.'-'.now()->format('Y-m-d-His').'.xls';

        $headers = [
            'Session',
            'Date',
            'Time (IST)',
            'Full Name',
            'Mobile',
            'Email',
            'Submissions',
            'Registration No.',
            'Form Source',
            'Program',
            'Category',
            'City',
            'State',
            'Profession Category',
            'Business / Company',
            'Business Category',
            'Product / Service',
            'Message',
            'Status',
        ];

        return response()->streamDownload(function () use ($exportRows, $headers, $activeSession) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM so Excel opens Indian characters correctly.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers);

            foreach ($exportRows as $item) {
                $label = 'Session '.$activeSession;

                fputcsv($handle, [
                    $label,
                    $item->created_at?->format('d M Y') ?? '',
                    $item->created_at?->format('h:i A') ?? '',
                    $item->full_name ?? '',
                    $item->mobile ?? '',
                    $item->email ?? '',
                    $item->submission_count ?? 1,
                    $item->registration_number ?? '',
                    $item->formSourceLabel(),
                    $item->interested_program ?? $item->subject ?? '',
                    $item->category ?? '',
                    $item->city ?? '',
                    $item->state ?? '',
                    $item->business_profession_category ?? '',
                    $item->organization_name ?? '',
                    $item->business_category ?? '',
                    $item->products_services ?? '',
                    $item->message ?? '',
                    $item->status ?? '',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    private function dashboard(Request $request): View|RedirectResponse
    {
        $today = now()->toDateString();
        $filters = $this->filtersFromRequest($request);
        $allMatching = $this->filteredSubmissions($filters);
        $submissions = $this->uniqueByMobile($allMatching);
        $totalMatching = $allMatching->count();
        $sessionMap = bns_reporting_session_number_map();
        $grouped = $this->groupSubmissionsBySession($allMatching, $sessionMap);
        $activeSession = $this->activeSessionFromRequest($request);
        $allowed = bns_intro_session_allowed_numbers();

        $countSource = static function ($rows, string $source): int {
            return $rows->filter(fn ($row) => $row->resolvedFormSource() === $source)->count();
        };

        $sessionEvents = [];
        $paidIds = Schema::hasTable('admission_payments')
            ? array_fill_keys(CrmLeadStatus::paidInquiryIds(), true)
            : [];
        $stats = [
            'unique_mobiles' => 0,
            'intro_session' => 0,
            'inquiry' => 0,
            'quick_register' => 0,
            'pending' => $submissions->filter(fn (ContactInquiry $row) => ($row->status ?? '') === 'pending')->count(),
            'contact_page' => ($grouped[0] ?? collect())
                ->filter(fn ($row) => $row->resolvedFormSource() === 'contact-page')
                ->count(),
            'filtered_total' => $totalMatching,
        ];

        foreach ($allowed as $sessionNo) {
            $rows = $grouped[$sessionNo] ?? collect();
            $intro = $countSource($rows, 'intro-session-modal');
            $inquiry = $countSource($rows, 'inquiry-modal');
            $confirm = $countSource($rows, 'register-quick-modal');
            $total = $rows->count();
            $paid = $rows->filter(fn (ContactInquiry $row) => isset($paidIds[(int) $row->id]))->count();

            $todayCount = $rows
                ->filter(fn (ContactInquiry $row) => $row->created_at && $row->created_at->toDateString() === $today)
                ->count();

            $sessionEvents[$sessionNo] = bns_introduction_session($sessionNo);
            $stats['session_'.$sessionNo] = $total;
            $stats['session_'.$sessionNo.'_intro'] = $intro;
            $stats['session_'.$sessionNo.'_inquiry'] = $inquiry;
            $stats['session_'.$sessionNo.'_confirm'] = $confirm;
            $stats['session_'.$sessionNo.'_today'] = $todayCount;
            $stats['session_'.$sessionNo.'_paid'] = $paid;
            $stats['unique_mobiles'] += $total;
            $stats['intro_session'] += $intro;
            $stats['inquiry'] += $inquiry;
            $stats['quick_register'] += $confirm;
        }

        $stats['today'] = (int) ($stats['session_'.$activeSession.'_today'] ?? 0);

        $hasDateFilter = $filters['date_from'] !== '' || $filters['date_to'] !== '';
        $isTodayFilter = $filters['date_from'] === $today && $filters['date_to'] === $today;

        $session1Absent = $this->sessionAbsentRegistrations(1);
        $stats['session_1_registered'] = $session1Absent['registered'];
        $stats['session_1_attended'] = $session1Absent['attended'];
        $stats['session_1_absent'] = $session1Absent['absent'];

        return view('reporting.dashboard', [
            'submissions' => $submissions,
            'sessionGroups' => $grouped,
            'activeSession' => $activeSession,
            'sessionEvents' => $sessionEvents,
            'session1Absent' => $session1Absent['rows'],
            'totalMatching' => $totalMatching,
            'stats' => $stats,
            'search' => $filters['search'],
            'formSourceFilter' => $filters['form_source'],
            'categoryFilter' => $filters['category'],
            'programFilter' => $filters['program'],
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'hasDateFilter' => $hasDateFilter,
            'isTodayDefault' => $isTodayFilter,
            'formSourceOptions' => config('reporting.form_sources', []),
            'categoryOptions' => config('contact.form_categories', []),
            'programOptions' => config('contact.form.interested_programs', []),
        ]);
    }

    private function activeSessionFromRequest(Request $request): int
    {
        $allowed = bns_intro_session_allowed_numbers();
        $default = (int) config('intro_session_form.default_session_number', $allowed[0] ?? 1);
        if (! in_array($default, $allowed, true)) {
            $default = $allowed[0] ?? 1;
        }

        $session = (int) $request->query('session', $default);

        return in_array($session, $allowed, true) ? $session : $default;
    }

    /**
     * Group submissions by introduction session, then unique by mobile within each session.
     *
     * @param  Collection<int, ContactInquiry>  $submissions
     * @param  array<string, int>  $sessionMap
     * @return array<int, Collection<int, ContactInquiry>>
     */
    private function groupSubmissionsBySession(Collection $submissions, array $sessionMap): array
    {
        $allowed = bns_intro_session_allowed_numbers();
        $groups = [0 => collect()];
        foreach ($allowed as $sessionNo) {
            $groups[$sessionNo] = collect();
        }

        $primarySources = [
            'intro-session-modal',
            'inquiry-modal',
            'register-quick-modal',
        ];

        foreach ($submissions as $item) {
            $source = $item->resolvedFormSource();
            if (! in_array($source, $primarySources, true)) {
                $groups[0]->push($item);
                continue;
            }

            $mobile = ContactInquiry::normalizeMobile($item->mobile);
            $key = $mobile !== '' ? $mobile : 'record-'.$item->id;
            $chosen = (int) ($item->intro_session_number ?? 0);
            $session = in_array($chosen, $allowed, true)
                ? $chosen
                : (int) ($sessionMap[$key] ?? 0);

            if (in_array($session, $allowed, true)) {
                $item->intro_session_number = $session;
                $groups[$session]->push($item);
            } else {
                $groups[0]->push($item);
            }
        }

        foreach ($groups as $sessionNo => $rows) {
            $groups[$sessionNo] = $this->uniqueByMobile($rows);
        }

        return $groups;
    }

    /** @return array{search: string, form_source: string, category: string, program: string, date_from: string, date_to: string} */
    private function filtersFromRequest(Request $request): array
    {
        return [
            'search' => trim((string) $request->query('q', '')),
            'form_source' => (string) $request->query('form_source', ''),
            'category' => (string) $request->query('category', ''),
            'program' => (string) $request->query('program', ''),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
        ];
    }

    /**
     * @param  array{search: string, form_source: string, category: string, program: string, date_from: string, date_to: string}  $filters
     * @return array{0: Collection<int, ContactInquiry>, 1: int}
     */
    private function filteredUniqueSubmissions(array $filters): array
    {
        $allMatching = $this->filteredSubmissions($filters);

        return [$this->uniqueByMobile($allMatching), $allMatching->count()];
    }

    /**
     * @param  array{search: string, form_source: string, category: string, program: string, date_from: string, date_to: string}  $filters
     * @return Collection<int, ContactInquiry>
     */
    private function filteredSubmissions(array $filters): Collection
    {
        $query = ContactInquiry::query()->latest();

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('registration_number', 'like', "%{$search}%")
                    ->orWhere('full_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('state', 'like', "%{$search}%")
                    ->orWhere('message', 'like', "%{$search}%")
                    ->orWhere('organization_name', 'like', "%{$search}%")
                    ->orWhere('business_profession_category', 'like', "%{$search}%")
                    ->orWhere('business_category', 'like', "%{$search}%")
                    ->orWhere('products_services', 'like', "%{$search}%");
            });
        }

        if ($filters['form_source'] !== '') {
            if ($filters['form_source'] === 'unknown') {
                $query->where(function ($builder) {
                    $builder
                        ->whereNull('form_source')
                        ->orWhere('form_source', '')
                        ->orWhere('form_source', 'unknown');
                });
            } else {
                $query->where('form_source', $filters['form_source']);
            }
        }

        if ($filters['category'] !== '') {
            $query->where('category', $filters['category']);
        }

        if ($filters['program'] !== '') {
            $query->where('interested_program', $filters['program']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        return $query->get();
    }

    /**
     * @param  Collection<int, ContactInquiry>  $rows
     * @return Collection<int, ContactInquiry>
     */
    private function uniqueByMobile(Collection $rows): Collection
    {
        return $rows
            ->groupBy(function (ContactInquiry $item) {
                $mobile = ContactInquiry::normalizeMobile($item->mobile);

                return $mobile !== '' ? $mobile : 'record-'.$item->id;
            })
            ->map(function ($group) {
                $latest = $group->sortByDesc(fn (ContactInquiry $item) => $item->created_at)->first();
                $latest->submission_count = $group->count();

                return $latest;
            })
            ->sortByDesc(fn (ContactInquiry $item) => $item->created_at)
            ->values();
    }

    /**
     * @param  Collection<int, SessionAttendance>|null  $rows
     * @return array<string, int>
     */
    private function attendanceSessionCounts(?Collection $rows = null): array
    {
        $stats = [];
        foreach (bns_intro_session_allowed_numbers() as $sessionNo) {
            $stats['session_'.$sessionNo] = $rows
                ? $rows->where('session_number', $sessionNo)->count()
                : SessionAttendance::query()->where('session_number', $sessionNo)->count();
        }

        return $stats;
    }

    private function countUniqueMobiles($query): int
    {
        return $query->get()
            ->groupBy(function (ContactInquiry $item) {
                $mobile = ContactInquiry::normalizeMobile($item->mobile);

                return $mobile !== '' ? $mobile : 'record-'.$item->id;
            })
            ->count();
    }

    /** @return array<int, string> */
    private function gstInvoiceNumbers(): array
    {
        $numbers = [];
        $sequenceByYear = [];
        $rows = AdmissionPayment::query()
            ->where('status', AdmissionPayment::STATUS_SUCCESS)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get(['id', 'paid_at', 'created_at']);

        foreach ($rows as $row) {
            $at = $row->paid_at ?? $row->created_at;
            $year = $at?->timezone('Asia/Kolkata')->format('Y') ?? now('Asia/Kolkata')->format('Y');
            $sequenceByYear[$year] = ($sequenceByYear[$year] ?? 0) + 1;
            $numbers[$row->id] = sprintf('BNS/GST/%s/%04d', $year, $sequenceByYear[$year]);
        }

        return $numbers;
    }

    /** @return array<int, string> */
    private function gstCreditNoteNumbers(): array
    {
        $numbers = [];
        $sequenceByYear = [];
        $rows = AdmissionPayment::query()
            ->where('status', AdmissionPayment::STATUS_SUCCESS)
            ->where('refund_status', AdmissionPayment::REFUND_STATUS_SUCCESS)
            ->orderBy('refunded_at')
            ->orderBy('id')
            ->get(['id', 'refunded_at', 'paid_at', 'created_at']);

        foreach ($rows as $row) {
            $at = $row->refunded_at ?? $row->paid_at ?? $row->created_at;
            $year = $at?->timezone('Asia/Kolkata')->format('Y') ?? now('Asia/Kolkata')->format('Y');
            $sequenceByYear[$year] = ($sequenceByYear[$year] ?? 0) + 1;
            $numbers[$row->id] = sprintf('BNS/CN/%s/%04d', $year, $sequenceByYear[$year]);
        }

        return $numbers;
    }

    /**
     * @param  Collection<string, ContactInquiry>  $inquiries
     */
    private function inquiryForPayment(AdmissionPayment $payment, Collection $inquiries): ?ContactInquiry
    {
        $payable = $payment->payable;
        if ($payable instanceof ContactInquiry) {
            return $payable;
        }

        $reg = trim((string) $payment->registration_number);
        if ($reg !== '' && $inquiries->has($reg)) {
            return $inquiries->get($reg);
        }

        return null;
    }

    /**
     * @return array{
     *     organization: string,
     *     occupation: string,
     *     profession: string,
     *     category: string,
     *     products: string,
     *     address: string,
     *     city: string,
     *     state: string,
     *     pin: string,
     *     gstin: string
     * }
     */
    private function businessDetailsForInquiry(?ContactInquiry $inquiry, AdmissionPayment $payment): array
    {
        $payable = $payment->payable;
        $formData = is_object($payable) && is_array($payable->form_data ?? null) ? $payable->form_data : [];

        $value = static function (?string ...$candidates): string {
            foreach ($candidates as $candidate) {
                $trimmed = trim((string) $candidate);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }

            return '—';
        };

        return [
            'organization' => $value(
                $inquiry?->organization_name,
                is_object($payable) ? ($payable->organization_name ?? null) : null,
                $formData['organization_name'] ?? null,
                $formData['business_name'] ?? null,
                $payment->customer_name
            ),
            'occupation' => $value(
                $inquiry?->occupation,
                is_object($payable) ? ($payable->occupation ?? null) : null,
                $formData['occupation'] ?? null
            ),
            'profession' => $value(
                $inquiry?->business_profession_category,
                is_object($payable) ? ($payable->business_profession_category ?? null) : null,
                $formData['business_profession_category'] ?? null
            ),
            'category' => $value(
                $inquiry?->business_category,
                is_object($payable) ? ($payable->business_category ?? null) : null,
                $formData['business_category'] ?? null
            ),
            'products' => $value(
                $inquiry?->products_services,
                is_object($payable) ? ($payable->products_services ?? null) : null,
                $formData['products_services'] ?? null
            ),
            'address' => $value(
                $inquiry?->address,
                is_object($payable) ? ($payable->address ?? null) : null,
                $formData['address'] ?? null
            ),
            'city' => $value(
                $inquiry?->city,
                is_object($payable) ? ($payable->city ?? null) : null,
                $formData['city'] ?? null
            ),
            'state' => $value(
                $inquiry?->state,
                is_object($payable) ? ($payable->state ?? null) : null,
                $formData['state'] ?? null
            ),
            'pin' => $value(
                $inquiry?->pin_code,
                is_object($payable) ? ($payable->pin_code ?? null) : null,
                $formData['pin_code'] ?? null
            ),
            'gstin' => $value(
                $inquiry?->gst_no,
                is_object($payable) ? ($payable->gst_no ?? null) : null,
                $formData['gst_no'] ?? null
            ),
        ];
    }

    /**
     * @param  Collection<string, ContactInquiry>  $inquiries
     * @return array{gstin: string, pan: string, legal_name: string, business: string, state: string, city: string}
     */
    private function gstInvoiceProfile(AdmissionPayment $payment, Collection $inquiries): array
    {
        $payable = $payment->payable;
        $inquiry = $payable instanceof ContactInquiry
            ? $payable
            : $inquiries->get((string) $payment->registration_number);
        $formData = is_object($payable) && is_array($payable->form_data ?? null) ? $payable->form_data : [];
        $gstin = strtoupper(trim((string) (
            ($inquiry?->gst_no ?? null)
            ?: (is_object($payable) ? ($payable->gst_no ?? null) : null)
            ?: ($formData['gst_no'] ?? '')
        )));
        $validGstin = (bool) preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin);
        $state = trim((string) ($inquiry?->state ?? (is_object($payable) ? ($payable->state ?? null) : null) ?: ($formData['state'] ?? '')));
        if ($validGstin) {
            $state = $this->gstStateName(substr($gstin, 0, 2)) ?: $state;
        }
        if ($state === '') {
            $state = 'Gujarat';
        }

        $business = trim((string) (
            ($inquiry?->organization_name ?? null)
            ?: (is_object($payable) ? ($payable->organization_name ?? null) : null)
            ?: ($formData['organization_name'] ?? $formData['business_name'] ?? '')
        ));
        if ($business === '') {
            $business = (string) ($payment->customer_name ?: '');
        }

        return [
            'gstin' => $validGstin ? $gstin : 'B2C',
            'pan' => $validGstin ? substr($gstin, 2, 10) : '',
            'legal_name' => $business,
            'business' => $business,
            'state' => $state,
            'city' => trim((string) ($inquiry?->city ?? (is_object($payable) ? ($payable->city ?? null) : null) ?: ($formData['city'] ?? ''))),
        ];
    }

    /** @return array{taxable: float, cgst: float, sgst: float, igst: float, gst: float, split: string} */
    private function gstTaxSplit(float $invoiceTotal, string $state): array
    {
        $taxable = round($invoiceTotal / 1.18, 2);
        $gst = round($invoiceTotal - $taxable, 2);
        $intraState = strcasecmp(trim($state), 'Gujarat') === 0;

        if ($intraState) {
            $cgst = round($gst / 2, 2);

            return [
                'taxable' => $taxable,
                'cgst' => $cgst,
                'sgst' => round($gst - $cgst, 2),
                'igst' => 0.0,
                'gst' => $gst,
                'split' => 'CGST+SGST',
            ];
        }

        return [
            'taxable' => $taxable,
            'cgst' => 0.0,
            'sgst' => 0.0,
            'igst' => $gst,
            'gst' => $gst,
            'split' => 'IGST',
        ];
    }

    private function gstStateName(string $code): string
    {
        return [
            '01' => 'Jammu and Kashmir',
            '02' => 'Himachal Pradesh',
            '03' => 'Punjab',
            '04' => 'Chandigarh',
            '05' => 'Uttarakhand',
            '06' => 'Haryana',
            '07' => 'Delhi',
            '08' => 'Rajasthan',
            '09' => 'Uttar Pradesh',
            '10' => 'Bihar',
            '11' => 'Sikkim',
            '12' => 'Arunachal Pradesh',
            '13' => 'Nagaland',
            '14' => 'Manipur',
            '15' => 'Mizoram',
            '16' => 'Tripura',
            '17' => 'Meghalaya',
            '18' => 'Assam',
            '19' => 'West Bengal',
            '20' => 'Jharkhand',
            '21' => 'Odisha',
            '22' => 'Chhattisgarh',
            '23' => 'Madhya Pradesh',
            '24' => 'Gujarat',
            '26' => 'Dadra and Nagar Haveli and Daman and Diu',
            '27' => 'Maharashtra',
            '29' => 'Karnataka',
            '30' => 'Goa',
            '31' => 'Lakshadweep',
            '32' => 'Kerala',
            '33' => 'Tamil Nadu',
            '34' => 'Puducherry',
            '35' => 'Andaman and Nicobar Islands',
            '36' => 'Telangana',
            '37' => 'Andhra Pradesh',
            '38' => 'Ladakh',
        ][$code] ?? '';
    }

    private function xlsxOpenRow(int $row, int $height): string
    {
        return '<row r="'.$row.'" ht="'.$height.'" customHeight="1">';
    }

    private function xlsxTextRow(int $row, array $values, int $style, int $height = 20): string
    {
        $cells = '';
        foreach (array_values($values) as $index => $value) {
            $cells .= $this->xlsxTextCell($this->xlsxColumn($index + 1).$row, (string) $value, $style);
        }

        return $this->xlsxOpenRow($row, $height).$cells.'</row>';
    }

    private function xlsxTextCell(string $ref, string $value, int $style): string
    {
        $value = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.$value.'</t></is></c>';
    }

    private function xlsxNumberCell(string $ref, string $value, int $style): string
    {
        return '<c r="'.$ref.'" s="'.$style.'"><v>'.$value.'</v></c>';
    }

    private function xlsxColumn(int $index): string
    {
        $column = '';
        while ($index > 0) {
            $index--;
            $column = chr(65 + ($index % 26)).$column;
            $index = intdiv($index, 26);
        }

        return $column;
    }

    /**
     * @param  list<string>  $merges
     */
    private function writePaymentsXlsx(
        string $rowsXml,
        string $filterRange,
        array $merges,
        string $dimension,
        string $sheetName = 'GST Invoices'
    ): string {
        $sheetName = trim(str_replace(['\\', '/', '*', '?', ':', '[', ']'], ' ', $sheetName));
        if ($sheetName === '') {
            $sheetName = 'GST Invoices';
        }
        $sheetName = mb_substr($sheetName, 0, 31);
        if (! class_exists(\ZipArchive::class)) {
            throw new RuntimeException('Excel export needs the PHP Zip extension.');
        }

        $mergeXml = '';
        foreach ($merges as $ref) {
            $mergeXml .= '<mergeCell ref="'.htmlspecialchars($ref, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"/>';
        }

        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<dimension ref="'.$dimension.'"/>'
            .'<sheetViews><sheetView tabSelected="1" workbookViewId="0"><pane ySplit="6" topLeftCell="A7" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="16"/>'
            .'<cols>'
            .'<col min="1" max="1" width="8" customWidth="1"/>'
            .'<col min="2" max="2" width="22" customWidth="1"/>'
            .'<col min="3" max="3" width="14" customWidth="1"/>'
            .'<col min="4" max="4" width="24" customWidth="1"/>'
            .'<col min="5" max="5" width="18" customWidth="1"/>'
            .'<col min="6" max="6" width="14" customWidth="1"/>'
            .'<col min="7" max="8" width="24" customWidth="1"/>'
            .'<col min="9" max="10" width="16" customWidth="1"/>'
            .'<col min="11" max="12" width="14" customWidth="1"/>'
            .'<col min="13" max="13" width="28" customWidth="1"/>'
            .'<col min="14" max="14" width="12" customWidth="1"/>'
            .'<col min="15" max="15" width="14" customWidth="1"/>'
            .'<col min="16" max="18" width="12" customWidth="1"/>'
            .'<col min="19" max="21" width="14" customWidth="1"/>'
            .'<col min="22" max="22" width="22" customWidth="1"/>'
            .'<col min="23" max="23" width="22" customWidth="1"/>'
            .'<col min="24" max="24" width="14" customWidth="1"/>'
            .'<col min="25" max="25" width="18" customWidth="1"/>'
            .'</cols>'
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'<autoFilter ref="'.$filterRange.'"/>'
            .'<mergeCells count="'.count($merges).'">'.$mergeXml.'</mergeCells>'
            .'<pageSetup orientation="landscape" paperSize="9" fitToPage="1" fitToWidth="1" fitToHeight="0"/>'
            .'</worksheet>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            .'<fonts count="7">'
            .'<font><sz val="11"/><color rgb="FF0A1D37"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="18"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="13"/><color rgb="FF0A1D37"/><name val="Calibri"/></font>'
            .'<font><sz val="10"/><color rgb="FF64748B"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF0A1D37"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="8">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF0A1D37"/><bgColor rgb="FF0A1D37"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFB800"/><bgColor rgb="FFFFB800"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor rgb="FFF8FAFC"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE0F2FE"/><bgColor rgb="FFE0F2FE"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE07A2F"/><bgColor rgb="FFE07A2F"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFF7ED"/><bgColor rgb="FFFFF7ED"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="3">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left style="thin"><color rgb="FFE8EDF3"/></left><right style="thin"><color rgb="FFE8EDF3"/></right><top style="thin"><color rgb="FFE8EDF3"/></top><bottom style="thin"><color rgb="FFE8EDF3"/></bottom><diagonal/></border>'
            .'<border><left style="thin"><color rgb="FFC96A28"/></left><right style="thin"><color rgb="FFC96A28"/></right><top style="thin"><color rgb="FFC96A28"/></top><bottom style="thin"><color rgb="FFC96A28"/></bottom><diagonal/></border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="17">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="4" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="4" fillId="6" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="6" fillId="6" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'<xf numFmtId="164" fontId="0" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="5" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="6" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'</cellXfs>'
            .'</styleSheet>';

        $path = tempnam(sys_get_temp_dir(), 'bnsxlsx');
        if ($path === false) {
            throw new RuntimeException('Could not create the Excel file.');
        }
        @unlink($path);
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Could not create the Excel file.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.htmlspecialchars($sheetName, ENT_XML1 | ENT_QUOTES, 'UTF-8').'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        return $path;
    }

    /** @return array{search: string, program: string, payment_mode: string, date_from: string, date_to: string, paid_date: string, session: string} */
    private function paymentFiltersFromRequest(Request $request): array
    {
        $paidDate = trim((string) $request->query('paid_date', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        return [
            'search' => trim((string) $request->query('q', '')),
            'program' => trim((string) $request->query('program', '')),
            'payment_mode' => trim((string) $request->query('payment_mode', '')),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'paid_date' => $paidDate,
            'session' => '',
        ];
    }

    /**
     * @param  list<string>  $registrationNumbers
     * @return array<string, MembershipUpload>
     */
    private function membershipsByRegistration(array $registrationNumbers): array
    {
        $registrationNumbers = array_values(array_filter(array_map(
            static fn ($value) => trim((string) $value),
            $registrationNumbers
        )));

        if ($registrationNumbers === []) {
            return [];
        }

        return MembershipUpload::query()
            ->whereIn('registration_number', $registrationNumbers)
            ->latest('id')
            ->get()
            ->unique(fn (MembershipUpload $upload) => trim((string) $upload->registration_number))
            ->keyBy(fn (MembershipUpload $upload) => trim((string) $upload->registration_number))
            ->all();
    }

    /**
     * @param  list<string>  $registrationNumbers
     * @return array<string, AdmissionPayment>
     */
    private function successfulPaymentsByRegistration(array $registrationNumbers): array
    {
        $registrationNumbers = array_values(array_filter(array_map(
            static fn ($value) => trim((string) $value),
            $registrationNumbers
        )));

        if ($registrationNumbers === []) {
            return [];
        }

        return AdmissionPayment::query()
            ->where('status', AdmissionPayment::STATUS_SUCCESS)
            ->whereIn('registration_number', $registrationNumbers)
            ->latest('paid_at')
            ->latest('id')
            ->get()
            ->unique(fn (AdmissionPayment $payment) => trim((string) $payment->registration_number))
            ->keyBy(fn (AdmissionPayment $payment) => trim((string) $payment->registration_number))
            ->all();
    }

    /**
     * @param  array{search: string, program: string, payment_mode: string, date_from: string, date_to: string}  $filters
     * @return Collection<int, AdmissionPayment>
     */
    private function filteredSuccessfulPayments(array $filters): Collection
    {
        $query = AdmissionPayment::query()
            ->with('payable')
            ->where('status', AdmissionPayment::STATUS_SUCCESS)
            ->latest('paid_at');

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('registration_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', "%{$search}%")
                    ->orWhere('customer_mobile', 'like', "%{$search}%")
                    ->orWhere('merchant_txn_no', 'like', "%{$search}%")
                    ->orWhere('refund_merchant_txn_no', 'like', "%{$search}%")
                    ->orWhere('txn_id', 'like', "%{$search}%")
                    ->orWhere('payment_id', 'like', "%{$search}%");
            });
        }

        if ($filters['payment_mode'] !== '') {
            $query->where('payment_mode', $filters['payment_mode']);
        }

        if ($filters['date_from'] !== '' && ($filters['paid_date'] ?? '') === '') {
            $query->whereDate('paid_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '' && ($filters['paid_date'] ?? '') === '') {
            $query->whereDate('paid_at', '<=', $filters['date_to']);
        }

        $payments = $query->get()
            ->map(fn (AdmissionPayment $payment) => $this->decoratePayment($payment));

        if ($filters['program'] !== '') {
            $payments = $payments
                ->filter(fn (AdmissionPayment $payment) => $payment->display_program === $filters['program'])
                ->values();
        }

        if (($filters['paid_date'] ?? '') !== '') {
            $paidDate = $filters['paid_date'];
            $payments = $payments
                ->filter(fn (AdmissionPayment $payment) => $payment->paid_at?->timezone('Asia/Kolkata')->toDateString() === $paidDate)
                ->values();
        }

        return $payments;
    }

    /**
     * Four intro session dates. Counts and clicks are by paid date (IST), not session membership.
     *
     * @param  Collection<int, AdmissionPayment>  $payments
     * @return Collection<int, array{session: int, date: string, label: string, count: int}>
     */
    private function introSessionPaymentChips(Collection $payments): Collection
    {
        $chipDates = [
            ['session' => 4, 'date' => '2026-08-22'],
            ['session' => 3, 'date' => '2026-08-09'],
            ['session' => 2, 'date' => '2026-08-08'],
            ['session' => 1, 'date' => '2026-07-19'],
        ];

        return collect($chipDates)->map(function (array $chip) use ($payments) {
            $ymd = $chip['date'];

            return [
                'session' => $chip['session'],
                'date' => $ymd,
                'label' => \Illuminate\Support\Carbon::parse($ymd, 'Asia/Kolkata')->format('d M Y'),
                'count' => $payments
                    ->filter(fn (AdmissionPayment $payment) => $payment->paid_at?->timezone('Asia/Kolkata')->toDateString() === $ymd)
                    ->count(),
            ];
        })->values();
    }

    private function decoratePayment(AdmissionPayment $payment): AdmissionPayment
    {
        $formLabel = (string) config(
            "payment.form_type_map.{$payment->form_type}.label",
            str($payment->form_type ?: 'Registration')->replace('-', ' ')->title()
        );
        $program = $formLabel;

        if ($payment->form_type === 'intro-session') {
            $storedProgram = trim((string) ($payment->payable->interested_program ?? ''));
            $program = (string) (config("pay_now.programs.{$storedProgram}") ?: $storedProgram ?: $formLabel);
        }

        $payment->setAttribute('display_program', $program);
        $payment->setAttribute('display_location', trim(implode(', ', array_filter([
            $payment->payable->city ?? null,
            $payment->payable->state ?? null,
        ]))));
        $payment->setAttribute('display_business', $payment->payable->organization_name ?? null);

        return $payment;
    }

    /** @return array{search: string, status: string, date_from: string, date_to: string} */
    private function membershipFiltersFromRequest(Request $request): array
    {
        return [
            'search' => trim((string) $request->query('q', '')),
            'status' => trim((string) $request->query('status', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
        ];
    }

    /**
     * @param  array{search: string, status: string, date_from: string, date_to: string}  $filters
     * @return Collection<int, MembershipUpload>
     */
    private function filteredMembershipUploads(array $filters): Collection
    {
        $query = MembershipUpload::query()
            ->with(['trusteeVerifier', 'bnsVerifier'])
            ->latest();

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('membership_name', 'like', "%{$search}%")
                    ->orWhere('membership_no', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('registration_number', 'like', "%{$search}%");
            });
        }

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        return $query->get();
    }

    /** @return array{search: string, session: string, date_from: string, date_to: string} */
    private function attendanceFiltersFromRequest(Request $request): array
    {
        return [
            'search' => trim((string) $request->query('q', '')),
            'session' => trim((string) $request->query('session', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
        ];
    }

    /**
     * @param  array{search: string, session: string, date_from: string, date_to: string}  $filters
     * @return Collection<int, SessionAttendance>
     */
    private function filteredAttendances(array $filters): Collection
    {
        $query = SessionAttendance::query()
            ->with('inquiry')
            ->latest('attended_at');

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('registration_number', 'like', "%{$search}%")
                    ->orWhere('full_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('program', 'like', "%{$search}%");
            });
        }

        if ($filters['session'] !== '' && in_array((int) $filters['session'], bns_intro_session_allowed_numbers(), true)) {
            $query->where('session_number', (int) $filters['session']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('attended_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('attended_at', '<=', $filters['date_to']);
        }

        return $query->get();
    }

    /**
     * Registered unique mobiles for a session who have not marked attendance.
     *
     * @return array{rows: Collection<int, ContactInquiry>, registered: int, attended: int, absent: int}
     */
    private function sessionAbsentRegistrations(int $sessionNumber = 1): array
    {
        $breakdown = bns_session_attendance_breakdown($sessionNumber);

        return [
            'rows' => $breakdown['absent_rows'],
            'registered' => $breakdown['registered'],
            'attended' => $breakdown['present'],
            'absent' => $breakdown['absent'],
        ];
    }

    /** @deprecated Use sessionAbsentRegistrations() */
    private function session1AbsentRegistrations(): array
    {
        return $this->sessionAbsentRegistrations(1);
    }

    private function membershipForPayment(AdmissionPayment $payment): ?MembershipUpload
    {
        $registrationNumber = trim((string) $payment->registration_number);
        if ($registrationNumber === '') {
            return null;
        }

        return MembershipUpload::query()
            ->where('registration_number', $registrationNumber)
            ->latest('id')
            ->first();
    }

    private function refundOtpCacheKey(AdmissionPayment $payment): string
    {
        return 'reporting.refund_otp.payment.'.$payment->id.'.'.(Auth::id() ?: 'guest');
    }

    private function refundOtpResponse(
        Request $request,
        bool $success,
        string $message,
        int $errorStatus = 422
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => $success,
                'message' => $message,
            ], $success ? 200 : $errorStatus);
        }

        if ($success) {
            return back()->with('status', $message);
        }

        return back()->withErrors(['refund' => $message]);
    }

    private function ensureReportingAccess(): void
    {
        if (! Auth::user()?->isSopAdmin()) {
            abort(403, 'Administrator access required.');
        }
    }

    private function storedPassword(User $user): string
    {
        return (string) ($user->getAttributes()['password'] ?? '');
    }

    private function isBcryptHash(string $hash): bool
    {
        return str_starts_with($hash, '$2y$')
            || str_starts_with($hash, '$2a$')
            || str_starts_with($hash, '$2b$');
    }
}
