@props(['heading', 'users', 'test'])

@if ($users->isNotEmpty())
    <li
        class="px-4 py-4 last:pb-0 sm:px-0"
        data-test="{{ $test }}"
    >
        <h3 class="font-bold">{{ $heading }}</h3>
        {{-- A div, not a p: a staff name's tooltip renders a block element, which would close a p mid-list.
             inline-flex swallows the trailing whitespace x-user-name renders, which otherwise shows before the comma.
             wrap-anywhere (unlike break-words) lets those inline-flex boxes shrink, so a long name breaks. --}}
        <div class="wrap-anywhere [&>span:not(:last-child)]:after:content-[',_']">
            @foreach ($users as $user)
                <span><a
                        href="{{ $user->profile_url }}"
                        class="inline-flex hover:text-white"
                    ><x-user-name
                            :user="$user"
                            class="underline"
                        /></a></span>
            @endforeach
        </div>
    </li>
@endif
