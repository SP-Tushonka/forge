<x-slot:title>
    {{ __(':mod collaborators - The Forge', ['mod' => $this->mod->name]) }}
</x-slot>

<x-slot:description>
    {{ __('Who can do what on :mod.', ['mod' => $this->mod->name]) }}
</x-slot>

<x-slot:header>
    <h2 class="min-w-0 break-words text-xl font-semibold leading-tight text-gray-100">
        {{ __('Collaborators') }} for
        <a
            href="{{ $this->mod->detail_url }}"
            class="hover:underline"
        >{{ $this->mod->name }}</a>
    </h2>
</x-slot>

<div class="max-w-page mx-auto px-4 pt-6 sm:px-6 sm:pt-0 lg:px-8">
    <livewire:collaborators.matrix
        :subject-type="'mod'"
        :subject-id="$this->mod->id"
    />

    <livewire:collaborators.bans
        :subject-type="'mod'"
        :subject-id="$this->mod->id"
    />
</div>
