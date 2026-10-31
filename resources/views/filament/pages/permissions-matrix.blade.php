{{--
    Δικαιώματα (App\Filament\Pages\PermissionsMatrix): one group at a time, one row per PHPRunner
    permission name with the app screens that use it, and the six letters as tick boxes. Ticking
    stays in the browser; «Αποθήκευση» sends the group's masks ($wire.save). A row that differs
    from PHPRunner's file shows «PHPRunner» to put it back.
--}}
@php($m = $this->matrix())
<x-filament-panels::page>
    <div class="myat-perm" wire:key="perm-{{ $m['group'] }}"
        x-data="{
            rows: @js($m['rows']),
            saved: {}, now: {}, q: '', only: 'all', saving: false,
            names: { A: 'Προσθήκη', E: 'Αλλαγή', D: 'Διαγραφή', S: 'Προβολή', P: 'Εκτύπωση / εξαγωγή', I: 'Εισαγωγή' },
            order: 'AEDSPI',
            init() { this.rows.forEach((r) => { this.saved[r.name] = r.mask; this.now[r.name] = r.mask }) },
            norm(s) { return (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase() },
            has(r, l) { return this.now[r.name].includes(l) },
            sort(mask) { return [...this.order].filter((l) => mask.includes(l)).join('') },
            toggle(r, l) {
                let m = this.has(r, l) ? this.now[r.name].replace(l, '') : this.now[r.name] + l
                // Without view (S) nothing else makes sense; adding/editing/deleting implies view.
                if (l === 'S' && ! m.includes('S')) m = ''
                if (l !== 'S' && m.includes(l)) m += 'S'
                this.now[r.name] = this.sort(m)
            },
            all(r) { this.now[r.name] = this.now[r.name] === this.order ? '' : this.order },
            reset(r) { this.now[r.name] = r.file },
            resetAll() { this.rows.forEach((r) => this.now[r.name] = r.file) },
            undo() { this.rows.forEach((r) => this.now[r.name] = this.saved[r.name]) },
            get dirty() { return this.rows.filter((r) => this.now[r.name] !== this.saved[r.name]).length },
            get fromFile() { return this.rows.filter((r) => this.now[r.name] !== r.file).length },
            shown(r) {
                if (this.only === 'on' && this.now[r.name] === '') return false
                if (this.only === 'changed' && this.now[r.name] === r.file) return false
                const q = this.norm(this.q).trim()
                return q === '' || this.norm(r.name + ' ' + r.screens.join(' ')).includes(q)
            },
            async save() {
                this.saving = true
                try { await $wire.save(this.now); this.saved = { ...this.now } } finally { this.saving = false }
            },
        }">

        <div class="myat-perm-groups" role="tablist" aria-label="Ομάδα">
            @foreach ($this->groups() as $g)
                <button type="button" role="tab" @class(['is-on' => $g === $m['group']]) aria-selected="{{ $g === $m['group'] ? 'true' : 'false' }}"
                    wire:click="setGroup(@js($g))" :disabled="dirty > 0" :title="dirty > 0 ? 'Αποθηκεύστε ή αναιρέστε πρώτα τις αλλαγές' : ''">
                    {{ $this->groupLabel($g) }}
                </button>
            @endforeach
        </div>

        @if ($m['group'] === 'Admin')
            <p class="myat-perm-warn">Προσοχή: αλλαγές στον Admin κρύβουν οθόνες και από εσάς. Η οθόνη «Δικαιώματα» μένει πάντα ανοιχτή στους Admin.</p>
        @endif

        <div class="myat-perm-bar">
            <label class="myat-today-search">
                <x-filament::icon icon="heroicon-m-magnifying-glass" class="h-4 w-4" />
                <input type="search" x-model="q" placeholder="Οθόνη ή όνομα PHPRunner…">
            </label>
            <div class="myat-perm-seg" role="group" aria-label="Εμφάνιση">
                <button type="button" :class="{ 'is-on': only === 'all' }" x-on:click="only = 'all'">Όλες</button>
                <button type="button" :class="{ 'is-on': only === 'on' }" x-on:click="only = 'on'">Με δικαίωμα</button>
                <button type="button" :class="{ 'is-on': only === 'changed' }" x-on:click="only = 'changed'">Αλλαγμένες <b x-text="fromFile"></b></button>
            </div>
            <button type="button" class="myat-perm-link" x-show="fromFile > 0" x-on:click="resetAll()">Όλα όπως στο PHPRunner</button>
        </div>

        <div class="myat-perm-table" :class="{ 'is-busy': saving }">
            <table>
                <thead>
                    <tr>
                        <th>Οθόνη</th>
                        @foreach ($m['letters'] as $l)
                            <th class="is-letter" :title="names['{{ $l }}']"><span>{{ $l }}</span><small x-text="names['{{ $l }}']"></small></th>
                        @endforeach
                        <th class="is-letter"><span>Όλα</span></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="r in rows" :key="r.name">
                        <tr x-show="shown(r)" :class="{ 'is-dirty': now[r.name] !== saved[r.name], 'is-custom': now[r.name] !== r.file, 'is-off': now[r.name] === '' }">
                            <td class="myat-perm-name">
                                <p x-text="r.screens.length ? r.screens.join(' · ') : r.name"></p>
                                <small x-show="r.screens.length" x-text="r.name"></small>
                                <small x-show="! r.screens.length">δεν χρησιμοποιείται ακόμα στη νέα εφαρμογή</small>
                            </td>
                            <template x-for="l in [...order]" :key="l">
                                <td class="is-letter">
                                    <input type="checkbox" :checked="has(r, l)" x-on:change="toggle(r, l)" :aria-label="names[l] + ': ' + r.name">
                                </td>
                            </template>
                            <td class="is-letter"><input type="checkbox" :checked="now[r.name] === order" x-on:change="all(r)" :aria-label="'Όλα: ' + r.name"></td>
                            <td class="myat-perm-reset">
                                <button type="button" x-show="now[r.name] !== r.file" x-on:click="reset(r)"
                                    :title="'Στο PHPRunner: ' + (r.file || 'καμία πρόσβαση')">PHPRunner</button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="myat-perm-save" x-show="dirty > 0" x-cloak x-transition>
            <span><b x-text="dirty"></b> <span x-text="dirty === 1 ? 'αλλαγή' : 'αλλαγές'"></span> για {{ $this->groupLabel($m['group']) }}</span>
            <button type="button" class="myat-perm-undo" x-on:click="undo()">Αναίρεση</button>
            <button type="button" class="myat-perm-ok" x-on:click="save()" :disabled="saving">
                <span x-show="! saving">Αποθήκευση</span><span x-show="saving">Αποθήκευση…</span>
            </button>
        </div>
    </div>
</x-filament-panels::page>
