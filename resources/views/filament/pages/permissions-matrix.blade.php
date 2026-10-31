{{--
    Δικαιώματα (App\Filament\Pages\PermissionsMatrix): Entry or Admin, the side menu group by group,
    and for each screen Όχι / Προβολή / Πλήρης. Picking stays in the browser; «Αποθήκευση» sends the
    steps ($wire.save). «Όπως στο PHPRunner» puts the group back to the old app's rights.
--}}
@php($sections = $this->sections())
<x-filament-panels::page>
    <div class="myat-perm" wire:key="perm-{{ $group }}"
        x-data="{
            rows: @js(collect($sections)->flatMap(fn ($s) => $s['rows'])->map(fn ($r) => ['name' => $r['name'], 'level' => $r['level'], 'file' => $r['file']])->values()),
            saved: {}, now: {}, saving: false,
            init() { this.rows.forEach((r) => { this.saved[r.name] = r.level; this.now[r.name] = r.level }) },
            get dirty() { return this.rows.filter((r) => this.now[r.name] !== this.saved[r.name]).length },
            get fromFile() { return this.rows.filter((r) => this.now[r.name] !== r.file).length },
            resetAll() { this.rows.forEach((r) => this.now[r.name] = r.file) },
            undo() { this.rows.forEach((r) => this.now[r.name] = this.saved[r.name]) },
            async save() {
                this.saving = true
                try { await $wire.save(this.now); this.saved = { ...this.now } } finally { this.saving = false }
            },
        }">

        <div class="myat-perm-top">
            <div class="myat-perm-seg" role="tablist" aria-label="Ομάδα">
                @foreach (\App\Filament\Pages\PermissionsMatrix::GROUPS as $g)
                    <button type="button" role="tab" @class(['is-on' => $g === $group]) wire:click="setGroup(@js($g))"
                        :disabled="dirty > 0" :title="dirty > 0 ? 'Αποθηκεύστε ή αναιρέστε πρώτα τις αλλαγές' : ''">{{ $this->groupLabel($g) }}</button>
                @endforeach
            </div>
            <button type="button" class="myat-perm-link" x-show="fromFile > 0" x-on:click="resetAll()">Όπως στο PHPRunner</button>
        </div>
        <p class="myat-perm-help">
            <b>Προβολή</b>: βλέπει και εξάγει σε Excel. <b>Πλήρης</b>: και προσθέτει, αλλάζει, διαγράφει. Ισχύει για όλους τους χρήστες της ομάδας.
            @if ($group === 'Admin') Η οθόνη «Δικαιώματα» μένει πάντα ανοιχτή στους Admin. @endif
        </p>

        @foreach ($sections as $section)
            <section class="myat-perm-section">
                <h3>{{ $section['group'] }}</h3>
                @foreach ($section['rows'] as $row)
                    <div class="myat-perm-row" :class="{ 'is-dirty': now[@js($row['name'])] !== saved[@js($row['name'])] }">
                        <span class="myat-perm-label">{{ $row['label'] }}</span>
                        <div class="myat-perm-steps" role="radiogroup" aria-label="{{ $row['label'] }}">
                            @foreach (['none' => 'Όχι', 'view' => 'Προβολή', 'full' => 'Πλήρης'] as $level => $text)
                                <button type="button" role="radio" class="is-{{ $level }}"
                                    :class="{ 'is-on': now[@js($row['name'])] === '{{ $level }}' }"
                                    :aria-checked="now[@js($row['name'])] === '{{ $level }}'"
                                    x-on:click="now[@js($row['name'])] = '{{ $level }}'">{{ $text }}</button>
                            @endforeach
                        </div>
                        @if ($row['level'] === 'custom')
                            <small class="myat-perm-custom" x-show="now[@js($row['name'])] === 'custom'">ειδικό, από το PHPRunner ({{ $row['mask'] }})</small>
                        @endif
                    </div>
                @endforeach
            </section>
        @endforeach

        <div class="myat-perm-save" x-show="dirty > 0" x-cloak x-transition>
            <span><b x-text="dirty"></b> <span x-text="dirty === 1 ? 'αλλαγή' : 'αλλαγές'"></span></span>
            <button type="button" class="myat-perm-undo" x-on:click="undo()">Αναίρεση</button>
            <button type="button" class="myat-perm-ok" x-on:click="save()" :disabled="saving">
                <span x-show="! saving">Αποθήκευση</span><span x-show="saving">Αποθήκευση…</span>
            </button>
        </div>
    </div>
</x-filament-panels::page>
