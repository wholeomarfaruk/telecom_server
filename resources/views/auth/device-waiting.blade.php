{{-- What an unapproved browser sees instead of any page (EnsureDeviceApproved). --}}
@php $status = $approval?->status; @endphp
<x-auth-page title="{{ $status === 'pending' ? 'Waiting for approval' : ($status ? 'Device not allowed' : 'This device is not approved') }}">
    @if (! $device)
        <p class="text-sm text-gray-600">এই device চেনা যাচ্ছে না। Browser এ cookies চালু করে আবার চেষ্টা করুন।</p>
    @elseif ($status === 'pending')
        <div class="text-center">
            <p class="text-sm text-gray-600">Request পাঠানো হয়েছে। Admin approve করলে এই page নিজেই খুলে যাবে।</p>
            <p class="mt-3 text-2xl font-bold text-gray-900">#{{ $approval->id }}</p>
            <p class="text-xs text-gray-400">Admin কে এই নম্বরটা বলুন</p>
        </div>
        <script>setTimeout(function () { location.replace('/'); }, 8000);</script>
    @elseif ($status)
        <p class="text-sm text-gray-600">Admin এই device বন্ধ করে দিয়েছেন (#{{ $approval->id }})। দরকার হলে admin এর সাথে কথা বলুন।</p>
    @else
        <p class="text-sm text-gray-600">Admin approve না করা পর্যন্ত এই device এ কিছুই খুলবে না।</p>
        <form method="POST" action="{{ route('device-access') }}" class="space-y-3">
            @csrf
            <input name="name" type="text" value="{{ old('name') }}" maxlength="60" required placeholder="Your name / shop" autocomplete="name"
                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            <button type="submit" class="w-full px-4 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Ask for approval</button>
        </form>
    @endif
</x-auth-page>
