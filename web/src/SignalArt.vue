<script setup lang="ts">
// 同一幅矢量电台风景适配宽幅封面与窄屏，树线位置固定，切换路由时不闪动。
const pine = (x: number, y: number, size: number) => 'translate(' + x + ' ' + y + ') scale(' + size + ')'
const mast = (i: number) => 9 + i * 0.8
</script>
<template>
  <svg class="signal-art" viewBox="0 0 800 700" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
    <defs>
      <linearGradient id="sky73" x1="0" y1="0" x2="0.45" y2="1">
        <stop stop-color="#d0e8de" />
        <stop offset=".38" stop-color="#f3edd2" />
        <stop offset=".63" stop-color="#fbce96" />
        <stop offset="1" stop-color="#f4a676" />
      </linearGradient>
      <linearGradient id="sun73" x2="0.1" y2="1">
        <stop stop-color="#ff9151" />
        <stop offset="1" stop-color="#ed5228" />
      </linearGradient>
      <linearGradient id="lake73" x2="0" y2="1">
        <stop stop-color="#ffc68a" />
        <stop offset="1" stop-color="#73aba1" />
      </linearGradient>
      <pattern id="grain73" width="4" height="4" patternUnits="userSpaceOnUse">
        <circle r=".65" cx="1" cy="1" fill="#0d3b41" opacity=".26" />
      </pattern>
      <pattern id="hatch73" width="5" height="5" patternUnits="userSpaceOnUse" patternTransform="rotate(32)">
        <path d="M0 0V5" stroke="#f9e5c6" stroke-width="1" />
      </pattern>
      <g id="tree73" fill="currentColor">
        <path
          d="M0-55 -4-43 -2-44 -7-35 -4-36 -10-25 -6-26 -12-15 -7-17 -15-5 -1-8 -1 0 1 0 1-8 14-5 7-17 12-15 6-26 10-25 4-36 7-35 2-44 4-43Z"
        />
      </g>
    </defs>
    <rect width="800" height="700" fill="url(#sky73)" />
    <g fill="none" stroke="#285e60" stroke-width="1">
      <circle
        v-for="i in 7"
        :key="i"
        cx="573"
        cy="198"
        :r="i * 47 + 10"
        :opacity="0.19 - i * 0.017"
        :stroke-dasharray="i === 4 ? '4 5' : 'none'"
      />
    </g>
    <g fill="none" stroke="#e48041" stroke-width="2" opacity=".78">
      <path
        v-for="i in 3"
        :key="i"
        :d="
          'M' +
          (573 + 18 * i) +
          ' ' +
          (198 - 16 * i) +
          'q' +
          16 * i +
          ' ' +
          16 * i +
          ' 0 ' +
          32 * i +
          'M' +
          (573 - 18 * i) +
          ' ' +
          (198 - 16 * i) +
          'q' +
          -16 * i +
          ' ' +
          16 * i +
          ' 0 ' +
          32 * i
        "
      />
    </g>
    <circle cx="335" cy="365" r="108" fill="url(#sun73)" />
    <g fill="#fff4d5" opacity=".68">
      <path
        d="M45 281h233l-67-4-40-9-33 4-20 5zM199 298h119l-25-3-38-3-18 4zM386 325h228l-58-5-45-10-27 6-35 4zM666 248h149v-20l-51 6-25 8zM-6 331h150l-37-5-35 2-35-11-45 2z"
      />
    </g>
    <g stroke="#27494b" stroke-linecap="round" fill="none" stroke-width="1.8">
      <path d="M188 328q7-2 13 6 4-9 13-11M222 344q5-2 10 4 5-7 12-8M198 353q5-2 8 3 3-6 9-7" />
    </g>
    <path
      fill="#baac86"
      d="M0 321l67 31 40-5 73 39 42-17 39 13 48 6 25 10 36-7 74-48 34 16 44-28 46 13 51-27 60-38 18 12 29-18 36 20 38-21v260H0Z"
    />
    <path
      fill="#fce4ba"
      d="m407 368 37-25 29 14-19-3-12 3-4-5-15 15 2-7zM640 304l39-25 17 12 30-18 36 20-27-9-1 8-10-10-22 18-25-13-12 12 2-9z"
    />
    <path
      fill="#78968b"
      d="M0 355l95 18 35 26 52 4 40 16 72-11 34 16 43-10 83-26 22 6 50-28 36 9 34-17 34 12 26-16 26-5 41-21 55-16 48-25v230H0Z"
    />
    <path
      fill="url(#hatch73)"
      opacity=".26"
      d="M0 355l95 18 35 26 52 4 40 16 72-11 34 16-300 44zM454 388l22 6 50-28 36 9 34-17 34 12-170 50z"
    />
    <path
      fill="#467b76"
      d="M0 390l105 33 47 10 55-8 24 11 44 10 104-23 19 10 31-16 41 4 63-24 36-3 61-21 21-1 74-36 75-9v208H0Z"
    />
    <path fill="url(#lake73)" d="M0 454h800v197H0z" />
    <g stroke="#ffe6ad" stroke-linecap="round">
      <path
        v-for="i in 25"
        :key="i"
        :opacity="0.8 - i * 0.02"
        :stroke-width="1 + i * 0.075"
        :d="'M' + (298 + ((i * 29) % 47)) + ' ' + (455 + 4 * i) + 'h' + (28 + ((i * 37) % 54))"
      />
    </g>
    <path
      fill="#245659"
      d="M0 412l57-5 29 12 35 3 23 17 66 14 39 19 54 13-149-2 74 17-82 4-146-7ZM800 344l-95 7-120 64-102 10-47 21-41 4 90 9-81 9h396z"
    />
    <g color="#245659">
      <use
        v-for="i in 30"
        :key="i"
        href="#tree73"
        :transform="pine(i * 7, 410 + i * 1.8, 0.27 + ((i * 11) % 13) / 31)"
      />
    </g>
    <g stroke="#193c40" stroke-linejoin="round">
      <path d="M573 191v285M569 254l-14 220h36l-14-220M569 254h8" stroke-width="3" fill="none" />
      <g v-for="i in 11" :key="i" stroke-width="1.4" fill="none">
        <path
          :d="'M' + (573 - mast(i)) + ' ' + (254 + 18 * i) + 'h' + mast(i) * 2 + 'l' + -mast(i) * 2 + ' 18'"
        />
        <path :d="'M' + (573 - mast(i)) + ' ' + (254 + 18 * i) + 'l' + mast(i) * 2 + ' 18'" />
      </g>
      <path d="M570 265 394 516M575 263 756 456M568 333 437 501M583 333 705 455" fill="none" stroke-width="1" />
      <path
        d="M469 244l202-27M495 219l-28 2 20 51M531 214l21 47M580 208l17 46M625 203l18 44M661 199l17 43"
        fill="none"
        stroke-width="3"
      />
      <path
        d="M524 277l114-15M529 262l7 29M562 257l7 29M596 253l7 28M629 248l7 29"
        fill="none"
        stroke-width="2.2"
      />
      <path d="M572 304q14 137 53 159M583 338q32 66 117 105" fill="none" stroke-width="1.6" />
    </g>
    <circle cx="573" cy="191" r="4" fill="#ed532c" />
    <g color="#143f42">
      <use
        v-for="i in 54"
        :key="i"
        href="#tree73"
        :transform="pine(419 + i * 7.8, 509 - i * 1.98, 0.38 + ((i * 47) % 61) / 70)"
      />
    </g>
    <path
      fill="#133e42"
      d="M0 476l52 4 95 50 79 10 66 15 72-30 44-10 85-48 62-3 40-15 33 12 91-41 82-21v302H0Z"
    />
    <g transform="translate(590 412)">
      <path d="M0 27 34 2l63 11 12 24-6 2v24L9 59Z" fill="#fae3b2" />
      <path d="M34 2l19 30 56 5-13-26z" fill="#143438" />
      <path d="M57 32h44v31H57z" fill="#b9734c" />
      <path
        d="M24 39h15v24H24zM47 38h8v11h-8zM65 40h13v11H65zM85 40h11v11H85z"
        fill="#ffb248"
        stroke="#163d3d"
        stroke-width="1.6"
      />
      <path
        d="M9 23v42h96V34M-1 29 34 1l24 32 54 7M81 10V4h5v12"
        fill="none"
        stroke="#112f34"
        stroke-width="4"
      />
    </g>
    <g color="#0d3035">
      <use
        v-for="i in 34"
        :key="i"
        href="#tree73"
        :transform="pine(i * 9 - 10, 524 + i * 2.7, 1 + ((i * 19) % 17) / 15)"
      />
      <use
        v-for="i in 31"
        :key="i"
        href="#tree73"
        :transform="pine(421 + i * 13, 587 - i * 2.7, 0.8 + ((i * 12) % 17) / 20)"
      />
      <use href="#tree73" transform="translate(761 573) scale(4.6)" />
      <use href="#tree73" transform="translate(704 563) scale(2.9)" />
      <use href="#tree73" transform="translate(54 570) scale(3.7)" />
    </g>
    <path fill="#0d3035" d="M0 514l200 45 121 24 62-1 70-30 96-13 74-40 192-61v282H0z" />
    <rect width="800" height="700" fill="url(#grain73)" opacity=".48" />
  </svg>
</template>
