{{--
    Περιήγηση (App\Support\Walkthrough::forRequest): the steps of this screen's tour, one at a time.
    The part a step talks about is lit up (the rest of the screen dimmed) with a note beside it; on
    phones the note sits at the bottom. Steps whose part isn't on the screen are skipped.
    Closing or finishing marks the tour as seen; «Να μην εμφανίζονται ξανά» turns the tours off.
    Both go to route tour.state. Βοήθεια → Περιήγηση starts any tour again.
--}}
<div x-data="{
        tour: @js($tour),
        steps: [], i: 0, open: false, box: null, note: {}, phone: false,
        visible(el) {
            if (! el || ! el.getClientRects().length) return false
            const r = el.getBoundingClientRect(), s = getComputedStyle(el)
            return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && r.right > 0 && r.left < innerWidth
        },
        find(sel) {
            if (! sel) return null
            try { return [...document.querySelectorAll(sel)].find((el) => this.visible(el)) || null } catch (e) { return null }
        },
        init() {
            if (this.tour.auto === false) {
                const u = new URL(location.href); u.searchParams.delete('tour'); history.replaceState(history.state, '', u)
            }
            setTimeout(() => {
                this.steps = this.tour.steps.filter((s) => ! s.el || this.find(s.el))
                if (! this.steps.length) return
                this.open = true; this.go(0)
            }, 700)
            const again = () => this.open && this.place()
            addEventListener('resize', again); addEventListener('scroll', again, true)
        },
        get step() { return this.steps[this.i] || {} },
        go(n) {
            this.i = n
            const el = this.find(this.step.el)
            if (el) {
                el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'smooth' })
                setTimeout(() => this.place(), 350); setTimeout(() => this.place(), 800)
            }
            this.place()
            this.$nextTick(() => this.$refs.next?.focus({ preventScroll: true }))
        },
        place() {
            this.phone = innerWidth < 640
            const el = this.find(this.step.el)
            if (! el) { this.box = null; this.note = {}; return }
            const r = el.getBoundingClientRect(), pad = 6
            const top = Math.max(r.top - pad, 4), left = Math.max(r.left - pad, 4)
            const height = Math.min(r.bottom + pad, innerHeight - 4) - top, width = Math.min(r.right + pad, innerWidth - 4) - left
            this.box = { top: top + 'px', left: left + 'px', width: width + 'px', height: height + 'px' }
            // Phones: the note at the bottom, or at the top when the part is in the lower half.
            if (this.phone) { this.note = r.top + r.height / 2 > innerHeight / 2 ? { top: '12px', bottom: 'auto' } : {}; return }
            // Below the part, else above, else (a tall part like the menu) beside it.
            const w = 340, need = 230, x = Math.min(Math.max(left, 12), innerWidth - w - 12)
            if (innerHeight - (top + height) > need) this.note = { top: (top + height + 12) + 'px', left: x + 'px' }
            else if (top > need) this.note = { bottom: (innerHeight - top + 12) + 'px', left: x + 'px' }
            else if (innerWidth - (left + width) > w + 24) this.note = { top: Math.min(Math.max(top, 12), innerHeight - need) + 'px', left: (left + width + 12) + 'px' }
            else this.note = { top: Math.min(Math.max(top, 12), innerHeight - need) + 'px', left: Math.max(left - w - 12, 12) + 'px' }
        },
        send(action) {
            fetch(this.tour.saveUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '' },
                body: JSON.stringify({ action, key: this.tour.key }),
            }).catch(() => {})
        },
        next() { this.i < this.steps.length - 1 ? this.go(this.i + 1) : this.close() },
        back() { if (this.i > 0) this.go(this.i - 1) },
        close() { this.open = false; this.send('seen') },
        optOut() { this.open = false; this.send('off') },
    }"
    x-on:keydown.window="if (! open) return
        if ($event.key === 'Escape') close()
        if ($event.key === 'ArrowRight') next()
        if ($event.key === 'ArrowLeft') back()">
    <template x-if="open">
        <div class="myat-tour" :class="{ 'is-phone': phone, 'is-center': ! box }">
            <div class="myat-tour-block"></div>
            <div class="myat-tour-spot" x-show="box" :style="box"></div>
            <div class="myat-tour-dim" x-show="! box"></div>
            <div class="myat-tour-note" role="dialog" aria-modal="true" :aria-label="step.title" :style="note">
                <div class="myat-tour-head">
                    <span class="myat-tour-count"><span x-text="i + 1"></span> / <span x-text="steps.length"></span></span>
                    <button type="button" class="myat-tour-x" x-on:click="close()" aria-label="Κλείσιμο">&times;</button>
                </div>
                <p class="myat-tour-title" x-text="step.title"></p>
                <p class="myat-tour-text" x-text="step.text"></p>
                <div class="myat-tour-dots" aria-hidden="true">
                    <template x-for="(s, n) in steps" :key="n"><span :class="{ 'is-on': n === i }"></span></template>
                </div>
                <div class="myat-tour-actions">
                    <button type="button" class="myat-tour-off" x-on:click="optOut()">Να μην εμφανίζονται ξανά</button>
                    <button type="button" class="myat-tour-back" x-show="i > 0" x-on:click="back()">Πίσω</button>
                    <button type="button" class="myat-tour-next" x-ref="next" x-on:click="next()" x-text="i < steps.length - 1 ? 'Επόμενο' : 'Τέλος'"></button>
                </div>
                <p class="myat-tour-hint" x-show="i === 0">Θα τη βρείτε ξανά στη Βοήθεια → Περιήγηση.</p>
            </div>
        </div>
    </template>
</div>
