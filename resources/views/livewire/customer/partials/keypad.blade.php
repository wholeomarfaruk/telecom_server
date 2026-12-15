{{-- Big on-screen number pad for the shop tablet. The parent x-data has press(digit|'del'). --}}
<div class="grid grid-cols-3 gap-2 select-none">
    @foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'del'] as $key)
        @if ($key === 'clear')
            <button type="button" @click="$refs.f.value = ''; $refs.f.dispatchEvent(new Event('input'))"
                class="py-4 rounded-2xl bg-gray-100 text-base font-medium text-gray-500 active:bg-gray-200">মুছুন</button>
        @elseif ($key === 'del')
            <button type="button" @click="press('del')" class="py-4 rounded-2xl bg-gray-100 text-2xl text-gray-600 active:bg-gray-200"><i class="bx bx-arrow-back"></i></button>
        @else
            <button type="button" @click="press('{{ $key }}')" class="py-4 rounded-2xl bg-gray-50 border border-gray-200 text-2xl font-semibold text-gray-800 active:bg-indigo-100">{{ $key }}</button>
        @endif
    @endforeach
</div>
