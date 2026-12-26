<x-auth-page title="Forgot password" subtitle="We will email you a link to set a new password.">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-gray-700 mb-1.5">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" autofocus autocomplete="username" required
                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
        </div>
        <button type="submit" class="w-full px-5 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm">Send reset link</button>
    </form>
    <a href="{{ route('login') }}" class="block text-center text-sm text-gray-500 hover:text-indigo-600 transition">Back to login</a>
</x-auth-page>
