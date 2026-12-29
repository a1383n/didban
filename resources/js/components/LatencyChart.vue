<script setup lang="ts">
import { VisXYContainer, VisLine, VisAxis } from '@unovis/vue';
type Point = { ms: number; checked: string };
defineProps<{ points: Point[] }>();
const x = (_: Point, i: number) => i;
const y = (point: Point) => point.ms;
</script>
<template>
    <div class="my-4 rounded-xl border border-slate-500/20 p-5">
        <h2 class="mb-3 font-semibold">Response time · milliseconds</h2>
        <VisXYContainer v-if="points.length > 1" :data="points" :height="180"
            ><VisLine :x="x" :y="y" color="#0d9488" /><VisAxis type="y"
        /></VisXYContainer>
        <p v-else>Waiting for two samples.</p>
    </div>
</template>
