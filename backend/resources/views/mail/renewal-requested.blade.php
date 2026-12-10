<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><title>طلب تجديد اشتراك</title></head>
<body style="font-family: sans-serif; line-height: 1.6;">
<p>وصل طلب تجديد أو تغيير باقة من شركة <strong>{{ $company }}</strong> (رقم الشركة <bdi>{{ $tenantId }}</bdi>).</p>
<table cellpadding="4">
    <tr><td>المرسل</td><td>{{ $sender }}</td></tr>
    <tr><td>البريد</td><td dir="ltr">{{ $senderEmail }}</td></tr>
    @if ($senderPhone)
    <tr><td>الهاتف</td><td dir="ltr">{{ $senderPhone }}</td></tr>
    @endif
    <tr><td>الباقة المطلوبة</td><td>{{ $plan }}</td></tr>
    <tr><td>الدورة</td><td>{{ $cycle }}</td></tr>
</table>
@if ($text)
<p>الرسالة:</p>
<p style="white-space: pre-wrap;">{{ $text }}</p>
@endif
<p>سجّل الفترة المدفوعة من صفحة الشركة بعد استلام الدفعة.</p>
</body>
</html>
