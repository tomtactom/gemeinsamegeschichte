'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const context={document:{getElementById:()=>null}};
vm.createContext(context);vm.runInContext(fs.readFileSync('js/game-modes.js','utf8'),context);
const parse=context.mp3Frames;
const frame=new Uint8Array(417);frame.set([0xff,0xfb,0x90,0x00]); // MPEG1 Layer III 128kbps, 44.1kHz
const id3=new Uint8Array(10);id3.set([73,68,51,4,0,0,0,0,0,0]);
const tag=new Uint8Array(128);tag.set([84,65,71]);
const joined=new Uint8Array(10+2*417+128);joined.set(id3);joined.set(frame,10);joined.set(frame,427);joined.set(tag,844);
assert.equal(parse(joined).format,'3:44100:2');assert.equal(parse(joined).bytes.length,834);
const xing=joined.slice();xing.set([88,105,110,103],46);
assert.equal(parse(xing).bytes.length,417);
assert.throws(()=>parse(frame.slice(0,-1)),/Unvollständiger/);
assert.throws(()=>parse(new Uint8Array([0,1,2,3])),/Ungültiger/);
console.log('MP3 frame validation, tag removal and compatible segment assembly passed');
