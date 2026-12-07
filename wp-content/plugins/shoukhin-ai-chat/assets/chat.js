// Shoukhin AI Chat - "Mati"
// chat er shob kaj ei file e

var sgcHistory = [];      // kotha-barta (page bodlaleo thake, sessionStorage e)
var sgcBusy = false;      // uttor ashar shomoy abar send na kora
var sgcStoreKey = 'sgc_chat_v1';
// wp_localize_script shob kichu string kore dey ("0" o true hoy), tai number banai
var sgcProductId = parseInt(sgcData.productId, 10) || 0;


// ---------- page load hole ----------
document.addEventListener('DOMContentLoaded', function () {
	sgcLoadHistory();
	sgcShowChips();

	// footer e mode lekha
	var foot = document.getElementById('sgc-foot');
	if (sgcData.mode === 'ai') {
		foot.innerHTML = 'Powered by OpenAI · answers use live store data';
	} else {
		foot.innerHTML = 'Demo mode · answers from store data';
	}

	// age khola chilo? tahole abar khola rakhi
	if (sgcGet('open') === 'yes') {
		sgcOpen();
	}

	// product page e 8 second por chhoto ekta message (nudge)
	if (sgcProductId && sgcGet('nudged') !== 'yes') {
		setTimeout(function () {
			if (document.getElementById('sgc-box').style.display === 'none') {
				document.getElementById('sgc-nudge-text').innerHTML = 'Questions about <strong>' + sgcEscape(sgcData.productName) + '</strong>? Ask ' + sgcEscape(sgcData.botName) + '!';
				document.getElementById('sgc-nudge').style.display = 'flex';
				sgcSet('nudged', 'yes');
			}
		}, 8000);
	}

	// nudge e click korle chat khule jabe
	document.getElementById('sgc-nudge').onclick = function () {
		sgcOpen();
	};
});


// ---------- khola / bondho ----------
function sgcToggle() {
	var box = document.getElementById('sgc-box');
	if (box.style.display === 'none') {
		sgcOpen();
	} else {
		box.style.display = 'none';
		document.getElementById('sgc-launcher').style.display = 'flex';
		sgcSet('open', 'no');
	}
}

function sgcOpen() {
	document.getElementById('sgc-box').style.display = 'flex';
	document.getElementById('sgc-launcher').style.display = 'none';
	document.getElementById('sgc-nudge').style.display = 'none';
	sgcSet('open', 'yes');

	// prothombar khulle welcome message
	if (sgcHistory.length === 0) {
		var hello = sgcData.welcome;
		if (sgcProductId) {
			hello = hello + '\nI see you are looking at **' + sgcData.productName + '** – ask me anything about it.';
		}
		sgcAddMessage('bot', hello, [], true);
	}
	sgcScroll();
	document.getElementById('sgc-input').focus();
}

function sgcCloseNudge(e) {
	e.stopPropagation();
	document.getElementById('sgc-nudge').style.display = 'none';
}

// notun chat shuru
function sgcClear() {
	sgcHistory = [];
	sgcSave();
	document.getElementById('sgc-messages').innerHTML = '';
	sgcShowChips();
	sgcOpen();
}


// ---------- message pathano ----------
function sgcSend(e) {
	if (e) {
		e.preventDefault();
	}
	var input = document.getElementById('sgc-input');
	var text = input.value.trim();
	if (text === '' || sgcBusy) {
		return false;
	}
	input.value = '';
	sgcAsk(text);
	return false;
}

// chip e click korle oi lekha pathai
function sgcChip(btn) {
	sgcAsk(btn.textContent);
}

function sgcAsk(text) {
	// history te ager kotha (notun ta chara)
	var past = [];
	for (var i = 0; i < sgcHistory.length; i++) {
		if (!sgcHistory[i].welcome) {
			past.push({ role: sgcHistory[i].role, text: sgcHistory[i].text });
		}
	}

	sgcAddMessage('user', text, [], false);
	document.getElementById('sgc-chips').style.display = 'none';
	sgcTyping(true);
	sgcBusy = true;
	document.getElementById('sgc-send').disabled = true;

	var xhr = new XMLHttpRequest();
	xhr.open('POST', sgcData.askUrl, true);
	xhr.setRequestHeader('Content-Type', 'application/json');
	xhr.setRequestHeader('X-WP-Nonce', sgcData.nonce);
	xhr.timeout = 40000;

	xhr.onload = function () {
		sgcTyping(false);
		var data = null;
		try {
			data = JSON.parse(xhr.responseText);
		} catch (err) {
			data = null;
		}
		if (xhr.status === 200 && data && data.reply) {
			sgcAddMessage('bot', data.reply, data.products || [], false);
		} else {
			sgcAddMessage('bot', 'Sorry, something went wrong. Please try again or call +880 1700-000000.', [], false);
		}
		sgcDone();
	};
	xhr.onerror = xhr.ontimeout = function () {
		sgcTyping(false);
		sgcAddMessage('bot', 'Network problem – please check your internet and try again.', [], false);
		sgcDone();
	};

	xhr.send(JSON.stringify({
		message: text,
		history: past,
		productId: sgcProductId
	}));
}

function sgcDone() {
	sgcBusy = false;
	document.getElementById('sgc-send').disabled = false;
	document.getElementById('sgc-input').focus();
}


// ---------- screen e message dekhano ----------
function sgcAddMessage(role, text, products, isWelcome) {
	sgcHistory.push({ role: role, text: text, products: products, welcome: isWelcome });
	// beshi lomba hole purono gulo fele dei
	if (sgcHistory.length > 30) {
		sgcHistory = sgcHistory.slice(-30);
	}
	sgcSave();
	sgcDraw(role, text, products);
}

function sgcDraw(role, text, products) {
	var list = document.getElementById('sgc-messages');

	var row = document.createElement('div');
	row.className = 'sgc-msg sgc-' + role;
	row.innerHTML = sgcFormat(text);
	list.appendChild(row);

	// product card
	if (products && products.length) {
		var wrap = document.createElement('div');
		wrap.className = 'sgc-cards';
		for (var i = 0; i < products.length; i++) {
			wrap.appendChild(sgcCard(products[i]));
		}
		list.appendChild(wrap);
	}
	sgcScroll();
}

function sgcCard(p) {
	var card = document.createElement('div');
	card.className = 'sgc-card';
	var price = '<strong>' + sgcEscape(p.price) + '</strong>';
	if (p.regular) {
		price = '<del>' + sgcEscape(p.regular) + '</del> ' + price;
	}
	var html = '';
	if (p.image) {
		html += '<a href="' + sgcEscape(p.url) + '"><img src="' + sgcEscape(p.image) + '" alt=""></a>';
	}
	html += '<div class="sgc-card-body">';
	html += '<a class="sgc-card-name" href="' + sgcEscape(p.url) + '">' + sgcEscape(p.name) + '</a>';
	html += '<div class="sgc-card-price">' + price + '</div>';
	if (p.cart) {
		html += '<a class="sgc-card-btn" href="' + sgcEscape(p.cart) + '">Add to cart</a>';
	} else {
		html += '<span class="sgc-card-out">Out of stock</span>';
	}
	html += '</div>';
	card.innerHTML = html;
	return card;
}

// typing... dekhano
function sgcTyping(show) {
	var old = document.getElementById('sgc-typing');
	if (old) {
		old.parentNode.removeChild(old);
	}
	document.getElementById('sgc-status').innerHTML = show ? 'typing…' : 'Shoukhin Ghor shopping assistant';
	if (show) {
		var t = document.createElement('div');
		t.id = 'sgc-typing';
		t.className = 'sgc-msg sgc-bot sgc-typing';
		t.innerHTML = '<span></span><span></span><span></span>';
		document.getElementById('sgc-messages').appendChild(t);
		sgcScroll();
	}
}

function sgcShowChips() {
	var box = document.getElementById('sgc-chips');
	if (!box) {
		return;
	}
	var html = '';
	for (var i = 0; i < sgcData.chips.length; i++) {
		html += '<button type="button" onclick="sgcChip(this)">' + sgcEscape(sgcData.chips[i]) + '</button>';
	}
	box.innerHTML = html;
	// shudhu notun chat e chip dekhai
	box.style.display = sgcHistory.length > 1 ? 'none' : 'flex';
}

function sgcScroll() {
	var list = document.getElementById('sgc-messages');
	list.scrollTop = list.scrollHeight;
}


// ---------- lekha shundor kora (kintu safe) ----------
// age shob html escape kori, tarpor **bold**, link ar new line
function sgcFormat(text) {
	var safe = sgcEscape(text);
	safe = safe.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
	safe = safe.replace(/(https?:\/\/[^\s<)]+)/g, '<a href="$1">$1</a>');
	safe = safe.replace(/\n/g, '<br>');
	return safe;
}

function sgcEscape(str) {
	return String(str)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#39;');
}


// ---------- sessionStorage (page bodlaleo chat thake) ----------
function sgcSave() {
	sgcSet('history', JSON.stringify(sgcHistory));
}

function sgcLoadHistory() {
	var saved = sgcGet('history');
	if (!saved) {
		return;
	}
	try {
		sgcHistory = JSON.parse(saved) || [];
	} catch (err) {
		sgcHistory = [];
	}
	for (var i = 0; i < sgcHistory.length; i++) {
		sgcDraw(sgcHistory[i].role, sgcHistory[i].text, sgcHistory[i].products);
	}
}

// private window e storage kaj na korleo jeno error na hoy
function sgcGet(name) {
	try {
		return sessionStorage.getItem(sgcStoreKey + '_' + name);
	} catch (err) {
		return null;
	}
}

function sgcSet(name, value) {
	try {
		sessionStorage.setItem(sgcStoreKey + '_' + name, value);
	} catch (err) {
		// kichu korar nai
	}
}
