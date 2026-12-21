<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import HowToHint from '@/Components/HowToHint.vue';

const props = defineProps({ branchRows: Array, range: String, from: String, to: String, methods: Object, activeShopId: Number, totalReceived: Number });

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const ICON = { cash: '💵', bkash: '📱', nagad: '📲', bank: '🏦', card: '💳' };
const TINT = { cash: '#16a34a', bkash: '#e2136e', nagad: '#f26522', bank: '#2563eb', card: '#7c3aed' };
const RANGES = [['today', 'আজ'], ['week', '৭ দিন'], ['month', 'এই মাস'], ['year', 'এই বছর']];

function setRange(r) {
    router.get(route('app.paymentAccounts.index'), { range: r }, { preserveScroll: true, preserveState: true });
}

/* ---- add / take money ---- */
const entrySheet = ref(false);
const entryAcc = ref(null);
const entryForm = useForm({ kind: 'add', amount: '', note: '' });
function openEntry(acc, kind) {
    entryAcc.value = acc;
    entryForm.reset();
    entryForm.clearErrors();
    entryForm.kind = kind;
    entrySheet.value = true;
}
function saveEntry() {
    entryForm.post(route('app.paymentAccounts.entry', entryAcc.value.id), { preserveScroll: true, onSuccess: () => (entrySheet.value = false) });
}

/* ---- new account ---- */
const accSheet = ref(false);
const accForm = useForm({ shop_id: null, method: 'bkash', name: '', number: '' });
function openAccount(branch) {
    accForm.reset();
    accForm.clearErrors();
    accForm.shop_id = branch.id;
    accSheet.value = true;
}
function saveAccount() {
    accForm.post(route('app.paymentAccounts.store'), { preserveScroll: true, onSuccess: () => (accSheet.value = false) });
}
function standard(branch) {
    router.post(route('app.paymentAccounts.standard'), { shop_id: branch.id }, { preserveScroll: true });
}

/* ---- move between accounts ---- */
const trSheet = ref(false);
const trBranch = ref(null);
const trForm = useForm({ from_id: '', to_id: '', amount: '', note: '' });
function openTransfer(branch) {
    trBranch.value = branch;
    trForm.reset();
    trForm.clearErrors();
    trForm.from_id = branch.accounts[0]?.id ?? '';
    trForm.to_id = branch.accounts[1]?.id ?? '';
    trSheet.value = true;
}
function saveTransfer() {
    trForm.post(route('app.paymentAccounts.transfer'), { preserveScroll: true, onSuccess: () => (trSheet.value = false) });
}
const rangeLabel = computed(() => (props.from === props.to ? props.from : `${props.from} → ${props.to}`));
</script>

<template>
    <Head title="পেমেন্ট অ্যাকাউন্ট" />
    <AppLayout active="more">
        <div class="pgttl">পেমেন্ট অ্যাকাউন্ট</div>
        <div class="pgsub">কোন শাখায়, কোন অ্যাকাউন্টে কত টাকা জমা পড়ল — এক নজরে</div>

        <HowToHint text="প্রতিটি শাখার নিজস্ব অ্যাকাউন্ট (ক্যাশ ড্রয়ার, বিকাশ নম্বর, নগদ, ব্যাংক)। বিক্রির সময় ক্যাশিয়ার যে মাধ্যমে টাকা নেয়, সেটা ওই শাখার সেই অ্যাকাউন্টে জমা হিসাবে গোনা হয়। নিজে টাকা যোগ করতে বা তুলতে অ্যাকাউন্টের নিচের ＋ যোগ / － তোলা চাপুন। ফেরত বা বদলের টাকা এই হিসাব থেকে বাদ যায় না।" />

        <div class="seg" style="margin-bottom:12px">
            <button v-for="[k, l] in RANGES" :key="k" :class="{ on: range === k }" @click="setRange(k)">{{ l }}</button>
        </div>

        <div class="card" style="margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;gap:12px">
            <div>
                <div style="color:var(--mut);font-size:13px">সব শাখায় মোট জমা · {{ rangeLabel }}</div>
                <div style="font-size:26px;font-weight:850;color:var(--green)">{{ money(totalReceived) }}</div>
            </div>
            <div style="font-size:34px">🏦</div>
        </div>

        <div v-for="b in branchRows" :key="b.id" class="card" style="margin-bottom:16px;padding:0;overflow:hidden">
            <div style="padding:14px 16px;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
                <div style="min-width:0">
                    <div style="font-weight:800;font-size:16px">{{ b.name }}<span v-if="b.id === activeShopId" class="pill" style="margin-left:8px;font-size:11px">এখন এখানে</span></div>
                    <div style="font-size:12.5px;color:var(--mut);margin-top:2px">ক্যাশ হাতে {{ money(b.cash) }} · ব্যাংক/ওয়ালেট {{ money(b.bank) }}</div>
                </div>
                <div style="text-align:right">
                    <div style="font-size:12px;color:var(--mut)">এই সময়ে জমা</div>
                    <div style="font-size:19px;font-weight:850;color:var(--green)">{{ money(b.received) }}</div>
                </div>
            </div>

            <div v-if="!b.accounts.length" style="padding:18px 16px;text-align:center;color:var(--mut)">
                <div style="margin-bottom:10px">এই শাখায় এখনো কোনো অ্যাকাউন্ট নেই।</div>
                <button class="btn" style="max-width:320px;margin:0 auto" @click="standard(b)">ক্যাশ · বিকাশ · নগদ তৈরি করুন</button>
            </div>

            <div v-for="a in b.accounts" :key="a.id" :style="{ opacity: a.is_active ? 1 : 0.5 }" style="padding:12px 16px;border-bottom:1px solid var(--line)">
                <div style="display:flex;align-items:center;gap:12px">
                    <Link :href="route('app.paymentAccounts.show', { account: a.id, range })" style="display:flex;align-items:center;gap:12px;flex:1;min-width:0;text-decoration:none;color:inherit">
                        <div :style="{ background: TINT[a.method] + '1f', color: TINT[a.method] }" style="width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;flex:none">{{ ICON[a.method] }}</div>
                        <div style="min-width:0">
                            <div style="font-weight:750;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ a.name }}<span v-if="!a.is_active" style="font-weight:500;color:var(--mut)"> (বন্ধ)</span></div>
                            <div style="font-size:12.5px;color:var(--mut)">{{ methods[a.method] }}<template v-if="a.number"> · {{ a.number }}</template><template v-if="a.count"> · {{ a.count }}টি লেনদেন</template></div>
                        </div>
                    </Link>
                    <div style="text-align:right;flex:none">
                        <div style="font-weight:850;font-size:17px">{{ money(a.net) }}</div>
                        <div v-if="a.added || a.taken" style="font-size:11.5px;color:var(--mut)">
                            <template v-if="a.added">＋{{ money(a.added) }} </template><template v-if="a.taken">－{{ money(a.taken) }}</template>
                        </div>
                    </div>
                </div>
                <div style="display:flex;gap:8px;margin-top:10px;padding-left:54px">
                    <button class="btn sm ghost" style="width:auto;padding:6px 14px" @click="openEntry(a, 'add')">＋ যোগ</button>
                    <button class="btn sm ghost" style="width:auto;padding:6px 14px" @click="openEntry(a, 'take')">－ তোলা</button>
                </div>
            </div>

            <div v-if="b.unassigned.length" style="padding:10px 16px;font-size:12.5px;color:var(--gold2);background:var(--goldSoft)">
                অ্যাকাউন্ট ছাড়া জমা:
                <span v-for="u in b.unassigned" :key="u.method"> {{ methods[u.method] }} {{ money(u.amount) }};</span>
                — ওই মাধ্যমের একটি অ্যাকাউন্ট খুললে এগুলো সেখানে গোনা হবে।
            </div>

            <div v-if="b.accounts.length" style="padding:12px 16px;display:flex;gap:10px;flex-wrap:wrap">
                <button class="btn sm" style="width:auto;padding:8px 16px" @click="openAccount(b)">＋ নতুন অ্যাকাউন্ট</button>
                <button v-if="b.accounts.length > 1" class="btn sm ghost" style="width:auto;padding:8px 16px" @click="openTransfer(b)">⇄ টাকা সরান</button>
            </div>
        </div>

        <Sheet v-model="entrySheet" :title="entryForm.kind === 'add' ? 'টাকা যোগ করুন' : 'টাকা তোলা লিখুন'" :subtitle="entryAcc ? entryAcc.name : ''">
            <div class="seg" style="margin-bottom:12px">
                <button :class="{ on: entryForm.kind === 'add' }" @click="entryForm.kind = 'add'">＋ যোগ</button>
                <button :class="{ on: entryForm.kind === 'take' }" @click="entryForm.kind = 'take'">－ তোলা</button>
            </div>
            <div class="field">
                <label>পরিমাণ (৳)</label>
                <input v-model="entryForm.amount" type="number" inputmode="decimal" min="0" placeholder="0">
                <div v-if="entryForm.errors.amount" style="color:var(--rose);font-size:12px;margin-top:6px">{{ entryForm.errors.amount }}</div>
            </div>
            <div class="field"><label>নোট (ইচ্ছামতো)</label><input v-model="entryForm.note" placeholder="যেমন: মালিকের জমা"></div>
            <div style="font-size:12px;color:var(--mut);margin-bottom:12px">এটা শাখার {{ entryAcc && entryAcc.method === 'cash' ? 'ক্যাশ' : 'ব্যাংক/ওয়ালেট' }} ব্যালেন্সেও যোগ-বিয়োগ হবে।</div>
            <button class="btn" :disabled="entryForm.processing" @click="saveEntry">{{ entryForm.processing ? '...' : 'সেভ করুন' }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="entrySheet = false">বাতিল</button>
        </Sheet>

        <Sheet v-model="accSheet" title="নতুন অ্যাকাউন্ট" subtitle="যেমন: বিকাশ মার্চেন্ট, সিটি ব্যাংক">
            <div class="field">
                <label>ধরন</label>
                <select v-model="accForm.method"><option v-for="(l, k) in methods" :key="k" :value="k">{{ l }}</option></select>
            </div>
            <div class="field">
                <label>নাম</label>
                <input v-model="accForm.name" placeholder="যেমন: বিকাশ মার্চেন্ট">
                <div v-if="accForm.errors.name" style="color:var(--rose);font-size:12px;margin-top:6px">{{ accForm.errors.name }}</div>
            </div>
            <div class="field"><label>নম্বর (ইচ্ছামতো)</label><input v-model="accForm.number" placeholder="মোবাইল নম্বর / অ্যাকাউন্ট নম্বর"></div>
            <button class="btn" :disabled="accForm.processing" @click="saveAccount">{{ accForm.processing ? '...' : 'অ্যাকাউন্ট যোগ করুন' }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="accSheet = false">বাতিল</button>
        </Sheet>

        <Sheet v-model="trSheet" title="টাকা সরান" :subtitle="trBranch ? trBranch.name : ''">
            <div class="field">
                <label>কোথা থেকে</label>
                <select v-model="trForm.from_id"><option v-for="a in (trBranch?.accounts || [])" :key="a.id" :value="a.id">{{ a.name }}</option></select>
            </div>
            <div class="field">
                <label>কোথায়</label>
                <select v-model="trForm.to_id"><option v-for="a in (trBranch?.accounts || [])" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                <div v-if="trForm.errors.to_id || trForm.errors.from_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ trForm.errors.to_id || trForm.errors.from_id }}</div>
            </div>
            <div class="field">
                <label>পরিমাণ (৳)</label>
                <input v-model="trForm.amount" type="number" inputmode="decimal" min="0" placeholder="0">
                <div v-if="trForm.errors.amount" style="color:var(--rose);font-size:12px;margin-top:6px">{{ trForm.errors.amount }}</div>
            </div>
            <div class="field"><label>নোট (ইচ্ছামতো)</label><input v-model="trForm.note"></div>
            <button class="btn" :disabled="trForm.processing" @click="saveTransfer">{{ trForm.processing ? '...' : 'সরান' }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="trSheet = false">বাতিল</button>
        </Sheet>
    </AppLayout>
</template>
