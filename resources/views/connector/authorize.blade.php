<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>ResellerBrain – Claude সংযোগ</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px;background:#f3f4f6;color:#111827;font:16px/1.5 system-ui,-apple-system,"Segoe UI","Noto Sans Bengali",sans-serif}
        main{width:100%;max-width:420px;background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:24px}
        .brand{display:flex;align-items:center;gap:10px;font-weight:700;font-size:18px}
        .brand img{width:32px;height:32px;object-fit:contain}
        h1{font-size:20px;line-height:1.35;margin:18px 0 8px}
        p{margin:0 0 12px;color:#4b5563}
        ul{margin:0 0 16px;padding:12px 14px 12px 32px;background:#f9fafb;border-radius:12px;color:#374151;font-size:15px}
        label{display:block;font-weight:600;font-size:15px;margin:12px 0 4px}
        input{width:100%;padding:12px;border:1px solid #9ca3af;border-radius:10px;font:inherit}
        button{width:100%;min-height:48px;margin-top:16px;border-radius:10px;border:0;font:inherit;font-weight:700;cursor:pointer;background:#4338ca;color:#fff}
        button.plain{background:#fff;color:#374151;border:1px solid #d1d5db;margin-top:10px}
        input:focus-visible,button:focus-visible{outline:3px solid #a5b4fc;outline-offset:1px}
        .note{padding:10px 12px;border-radius:10px;margin:0 0 12px;font-size:15px}
        .bad{background:#fef2f2;color:#991b1b}
        .warn{background:#fffbeb;color:#92400e}
        .small{font-size:13px;margin:14px 0 0;color:#6b7280}
    </style>
</head>
<body>
<main>
    <div class="brand"><img src="https://resellerbrain.com/resellerbrain-logo-icon.png" alt="">ResellerBrain</div>
    @if ($problem)
        <h1>সংযোগ করা যায়নি</h1>
        <p class="note bad" role="alert">{{ $problem }}</p>
    @else
        @if ($isAdmin)
        <h1>Claude-এর সাথে ResellerBrain অ্যাডমিন যুক্ত করুন</h1>
        <p class="note warn">এটি অ্যাডমিনের জন্য। আপনি নিজে Claude থেকে এটি শুরু না করলে বাতিল করুন।</p>
        <p>অনুমতি দিলে Claude পুরো ব্যবসার এই তথ্যগুলো দেখতে পারবে:</p>
        <ul>
            <li>সব অর্ডার, বিক্রি ও ক্যাশফ্লো</li>
            <li>কে কাকে কত টাকা দেবে, CarryBee-এর গরমিল</li>
            <li>ড্রপশিপার, ভেন্ডর, মার্কেটার, পণ্য ও স্টক</li>
            <li>WhatsApp চ্যাট, লিড, সাপোর্ট টিকেট ও KYC-এর অবস্থা</li>
        </ul>
        <p>ফোন নম্বর, ইমেইল, পাসওয়ার্ড ও KYC ডকুমেন্ট দেখতে পারবে না। কিছু বদলাতেও পারবে না।</p>
        @else
        <h1>Claude-এর সাথে ResellerBrain যুক্ত করুন</h1>
        <p>আপনার ড্রপশিপার অ্যাকাউন্ট দিয়ে লগইন করুন। Claude শুধু দেখতে পারবে:</p>
        <ul>
            <li>পণ্য, দাম ও স্টক</li>
            <li>আপনার নিজের অর্ডার ও ডেলিভারির অবস্থা</li>
            <li>আপনার ওয়ালেট ব্যালেন্স ও লেনদেন</li>
        </ul>
        <p>Claude অর্ডার দিতে, টাকা তুলতে বা কিছু বদলাতে পারবে না।</p>
        @endif
        @if ($isLocal)
            <p class="note warn">এই সংযোগটি আপনার নিজের কম্পিউটারের একটি প্রোগ্রামে যাবে। আপনি নিজে এটি শুরু না করলে বাতিল করুন।</p>
        @endif
        @if ($error)
            <p class="note bad" role="alert">{{ $error }}</p>
        @endif
        <form method="post" action="{{ $action }}">
            @foreach ($fields as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <label for="login">মোবাইল নম্বর বা ইমেইল</label>
            <input id="login" name="login" value="{{ $login }}" autocomplete="username" maxlength="191" required autofocus>
            <label for="password">পাসওয়ার্ড</label>
            <input id="password" name="password" type="password" autocomplete="current-password" maxlength="191" required>
            @if ($isAdmin)
                <label for="otp">Authenticator অ্যাপের ৬ সংখ্যার কোড</label>
                <input id="otp" name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
            @endif
            <button type="submit" name="action" value="allow">লগইন করে অনুমতি দিন</button>
            <button type="submit" name="action" value="cancel" class="plain" formnovalidate>বাতিল</button>
        </form>
        <p class="small">লগইনের পর আপনি ফিরে যাবেন: <strong>{{ $returnHost }}</strong>। Claude আপনার পাসওয়ার্ড দেখতে পায় না। পাসওয়ার্ড বদলালে সংযোগ বন্ধ হয়ে যাবে।</p>
    @endif
</main>
</body>
</html>
