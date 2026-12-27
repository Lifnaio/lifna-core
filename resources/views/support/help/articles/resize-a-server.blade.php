<p>Change a server's size when its sites need more memory or processor, for good or just for a busy day. Open <strong>Servers</strong>, choose the server, then
    its size.</p>

<h2>Change the size now</h2>
<ol>
    <li>Pick a new size and check the price.</li>
    <li>Confirm. The server goes offline for a few minutes, and every site on it goes with it.</li>
</ol>
<p>Moving up keeps the disk as it is, so you can move back down later. A server can't move to a size with a smaller disk than the one it has.</p>

<h2>Plan a bigger size for a busy day</h2>
<p>Under <strong>Bigger size for a busy day</strong>, choose the size, when it starts and when it ends. Lifna moves the server up, then back down. The sites go
    offline for a few minutes both times, so start it well before the rush.</p>

<h2>Let Lifna resize it</h2>
<p>With <strong>Auto resize</strong> on, Lifna moves the server up one size after it has been short of memory or processor for a day. You choose the largest
    size
    it may reach and the hour it may happen, in UTC. Lifna emails you when it does. It never moves a server back down by itself.</p>
<p>A bigger size costs more from the day it changes. A slow page isn't always a small server: check <strong>Performance</strong> under <a
        href="{{ route('support.help.show', 'monitoring') }}">Monitoring</a> first.</p>
