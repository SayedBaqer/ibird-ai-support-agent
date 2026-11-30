<?php
defined( 'ABSPATH' ) || exit;

/**
 * Customer-facing strings in English and Arabic. The widget picks its own language
 * (page language by default, switchable in the widget), so this does not follow the
 * WordPress locale. Server replies and the widget UI both come from here.
 */
class AIA_I18n {

	public static function t( string $key, string $lang, ...$args ): string {
		$lang = $lang === 'ar' ? 'ar' : 'en';
		$all  = self::strings();
		$s    = $all[ $lang ][ $key ] ?? ( $all['en'][ $key ] ?? $key );
		return $args ? vsprintf( $s, $args ) : $s;
	}

	/** Strings the widget needs in the browser (both languages). */
	public static function widget_strings(): array {
		$keys = [ 'title', 'placeholder', 'placeholder_search', 'send', 'btn_search', 'btn_warranty', 'btn_order', 'btn_person',
			'online', 'offline', 'back_at', 'whatsapp', 'keep_waiting', 'busy', 'name', 'mobile', 'serial_or_number',
			'order_number', 'check', 'submit', 'cancel', 'view', 'add_to_cart', 'choose_options', 'in_stock', 'out_of_stock',
			'close', 'error_network', 'open_chat', 'browse_all', 'you', 'team', 'assistant', 'offline_hint', 'required',
			'new_chat', 'did_you_mean', 'open_link', 'ask_search', 'ask_warranty', 'ask_order', 'handoff_ask', 'greeting' ];
		$out = [];
		foreach ( [ 'en', 'ar' ] as $l ) {
			foreach ( $keys as $k ) $out[ $l ][ $k ] = self::t( $k, $l );
			$out[ $l ]['greeting'] = AIA_Settings::text( 'greeting', $l );
			$out[ $l ]['offline_hint'] = AIA_Settings::text( 'offline', $l, 'offline_hint' );
		}
		return $out;
	}

	private static function strings(): array {
		return [
			'en' => [
				// Widget UI
				'title'              => 'Support',
				'placeholder'        => 'Type your message…',
				'placeholder_search' => 'e.g. incubator under 60',
				'send'               => 'Send',
				'btn_search'         => '🔎 Find a product',
				'btn_warranty'       => '🛡 My warranty',
				'btn_order'          => '📦 My order',
				'btn_person'         => '👤 Talk to a person',
				'online'             => 'Team online',
				'offline'            => 'Team offline',
				'back_at'            => 'back %s',
				'whatsapp'           => 'Message us on WhatsApp',
				'keep_waiting'       => 'Keep waiting',
				'busy'               => 'Our team is busy right now. You can keep waiting here or message us on WhatsApp.',
				'name'               => 'Your name',
				'mobile'             => 'Mobile number',
				'serial_or_number'   => 'Serial, invoice or order number',
				'order_number'       => 'Order number',
				'check'              => 'Check',
				'submit'             => 'Send to team',
				'cancel'             => 'Cancel',
				'view'               => 'View',
				'add_to_cart'        => 'Add to cart',
				'choose_options'     => 'Choose options',
				'in_stock'           => 'In stock',
				'out_of_stock'       => 'Out of stock',
				'close'              => 'Close',
				'error_network'      => 'Connection problem. Please try again.',
				'open_chat'          => 'Open support chat',
				'browse_all'         => 'See all results in the shop',
				'you'                => 'You',
				'team'               => 'Team',
				'assistant'          => 'Assistant',
				'required'           => 'Please fill in both fields.',
				'new_chat'           => 'New chat',
				'open_link'          => 'Open link',
				// Replies
				'greeting'           => 'Hi! I can find products, check your warranty or order, or connect you with our team.',
				'ask_search'         => 'What are you looking for? You can add a budget, e.g. “incubator under 60”.',
				'ask_warranty'       => 'Enter the serial number (on the machine label) or your invoice / order number, and the mobile number used for the purchase.',
				'ask_order'          => 'Enter your order number and the mobile number used for the order.',
				'handoff_ask'        => 'Our team will reply right here. Please share your name and mobile number.',
				'products_found'     => 'Here is what I found:',
				'products_none'      => 'I couldn’t find a matching product. Try other words, browse the shop, or ask our team.',
				'warranty_unavailable' => 'The warranty check isn’t available right now. Our team can check it for you.',
				'lookup_nomatch'     => 'We couldn’t match these details. Check the number and the mobile used at purchase, or ask our team.',
				'lookup_limit'       => 'Too many attempts. Please try again later, or ask our team.',
				'w_active'           => '%1$s, bought %2$s. Warranty active until %3$s (%4$d days left).',
				'w_expired'          => '%1$s, bought %2$s. Warranty ended on %3$s.',
				'w_lifetime'         => '%1$s, bought %2$s. Lifetime warranty.',
				'w_unknown'          => '%1$s, bought %2$s. No warranty period is recorded; our team can check it.',
				'w_serial'           => 'Serial: %s',
				'w_no_lines'         => 'This invoice has no items with a warranty or serial number.',
				'w_follow'           => 'Need help with it? Describe the problem, or talk to our team.',
				'order_status'       => 'Order #%1$s from %2$s: %3$s.',
				'order_items'        => 'Items: %s',
				'fallback'           => 'I can’t answer that yet. Try the buttons below, or talk to our team.',
				'did_you_mean'       => 'Did you mean:',
				'handoff_connecting' => 'Thanks %s! Your chat is with our team now. Someone will reply here shortly.',
				'staff_joined'       => '%s joined the chat.',
				'chat_closed'        => 'This chat was closed by our team. You can still ask me anything.',
				'chat_released'      => 'You’re back in the queue; the next available team member will reply.',
				'limit_messages'     => 'You’ve reached today’s message limit. Please message us on WhatsApp.',
				'limit_handoffs'     => 'You’ve asked for our team several times today. Please message us on WhatsApp.',
				'wa_customer'        => 'Hello %1$s, I need help. Ref %2$s',
				'wa_staff'           => 'Hello %1$s, this is %2$s from %3$s about your website chat (Ref %4$s).',
				'offline_hint'       => 'Our team is offline right now. Message us on WhatsApp and we’ll reply as soon as we can.',
				'st_pending'         => 'waiting for payment',
				'st_processing'      => 'being prepared',
				'st_on-hold'         => 'on hold',
				'st_completed'       => 'completed',
				'st_cancelled'       => 'cancelled',
				'st_refunded'        => 'refunded',
				'st_failed'          => 'payment failed',
				'st_out-for-delivery'=> 'out for delivery',
			],
			'ar' => [
				'title'              => 'الدعم',
				'placeholder'        => 'اكتب رسالتك…',
				'placeholder_search' => 'مثال: فقاسة أقل من 60',
				'send'               => 'إرسال',
				'btn_search'         => '🔎 ابحث عن منتج',
				'btn_warranty'       => '🛡 الضمان',
				'btn_order'          => '📦 طلبي',
				'btn_person'         => '👤 تحدث مع موظف',
				'online'             => 'الفريق متصل',
				'offline'            => 'الفريق غير متصل',
				'back_at'            => 'نعود %s',
				'whatsapp'           => 'راسلنا على واتساب',
				'keep_waiting'       => 'سأنتظر',
				'busy'               => 'فريقنا مشغول الآن. يمكنك الانتظار هنا أو مراسلتنا على واتساب.',
				'name'               => 'الاسم',
				'mobile'             => 'رقم الهاتف',
				'serial_or_number'   => 'الرقم التسلسلي أو رقم الفاتورة أو الطلب',
				'order_number'       => 'رقم الطلب',
				'check'              => 'تحقق',
				'submit'             => 'إرسال للفريق',
				'cancel'             => 'إلغاء',
				'view'               => 'عرض',
				'add_to_cart'        => 'أضف إلى السلة',
				'choose_options'     => 'اختر الخيارات',
				'in_stock'           => 'متوفر',
				'out_of_stock'       => 'غير متوفر',
				'close'              => 'إغلاق',
				'error_network'      => 'مشكلة في الاتصال. حاول مرة أخرى.',
				'open_chat'          => 'افتح محادثة الدعم',
				'browse_all'         => 'كل النتائج في المتجر',
				'you'                => 'أنت',
				'team'               => 'الفريق',
				'assistant'          => 'المساعد',
				'required'           => 'يرجى تعبئة الحقلين.',
				'new_chat'           => 'محادثة جديدة',
				'open_link'          => 'فتح الرابط',
				'greeting'           => 'مرحباً! أستطيع البحث عن المنتجات، والتحقق من الضمان أو الطلب، أو تحويلك إلى فريقنا.',
				'ask_search'         => 'عن ماذا تبحث؟ يمكنك ذكر الميزانية، مثال: «فقاسة أقل من 60».',
				'ask_warranty'       => 'أدخل الرقم التسلسلي (على ملصق الجهاز) أو رقم الفاتورة / الطلب، ورقم الهاتف المستخدم عند الشراء.',
				'ask_order'          => 'أدخل رقم الطلب ورقم الهاتف المستخدم في الطلب.',
				'handoff_ask'        => 'سيرد عليك فريقنا هنا. يرجى كتابة اسمك ورقم هاتفك.',
				'products_found'     => 'هذا ما وجدته:',
				'products_none'      => 'لم أجد منتجاً مطابقاً. جرّب كلمات أخرى، أو تصفح المتجر، أو اسأل فريقنا.',
				'warranty_unavailable' => 'خدمة التحقق من الضمان غير متاحة الآن. يمكن لفريقنا التحقق لك.',
				'lookup_nomatch'     => 'لم نتمكن من مطابقة هذه البيانات. تأكد من الرقم ورقم الهاتف المستخدم عند الشراء، أو اسأل فريقنا.',
				'lookup_limit'       => 'محاولات كثيرة. حاول لاحقاً أو اسأل فريقنا.',
				'w_active'           => '%1$s، تاريخ الشراء %2$s. الضمان ساري حتى %3$s (متبقٍ %4$d يوماً).',
				'w_expired'          => '%1$s، تاريخ الشراء %2$s. انتهى الضمان في %3$s.',
				'w_lifetime'         => '%1$s، تاريخ الشراء %2$s. ضمان مدى الحياة.',
				'w_unknown'          => '%1$s، تاريخ الشراء %2$s. لا توجد مدة ضمان مسجلة؛ يمكن لفريقنا التحقق.',
				'w_serial'           => 'الرقم التسلسلي: %s',
				'w_no_lines'         => 'لا تحتوي هذه الفاتورة على منتجات بضمان أو رقم تسلسلي.',
				'w_follow'           => 'تحتاج مساعدة؟ صف المشكلة أو تحدث مع فريقنا.',
				'order_status'       => 'الطلب #%1$s بتاريخ %2$s: %3$s.',
				'order_items'        => 'المنتجات: %s',
				'fallback'           => 'لا أستطيع الإجابة على هذا بعد. جرّب الأزرار أدناه أو تحدث مع فريقنا.',
				'did_you_mean'       => 'هل تقصد:',
				'handoff_connecting' => 'شكراً %s! تم تحويل محادثتك إلى فريقنا، وسيرد عليك أحدهم هنا قريباً.',
				'staff_joined'       => 'انضم %s إلى المحادثة.',
				'chat_closed'        => 'أغلق فريقنا هذه المحادثة. يمكنك سؤالي عن أي شيء.',
				'chat_released'      => 'عدت إلى قائمة الانتظار؛ سيرد عليك أول موظف متاح.',
				'limit_messages'     => 'وصلت إلى حد الرسائل لليوم. يرجى مراسلتنا على واتساب.',
				'limit_handoffs'     => 'طلبت التحدث مع فريقنا عدة مرات اليوم. يرجى مراسلتنا على واتساب.',
				'wa_customer'        => 'مرحباً %1$s، أحتاج مساعدة. المرجع %2$s',
				'wa_staff'           => 'مرحباً %1$s، معك %2$s من %3$s بخصوص محادثتك على الموقع (المرجع %4$s).',
				'offline_hint'       => 'فريقنا غير متصل الآن. راسلنا على واتساب وسنرد بأسرع وقت.',
				'st_pending'         => 'بانتظار الدفع',
				'st_processing'      => 'قيد التجهيز',
				'st_on-hold'         => 'معلّق',
				'st_completed'       => 'مكتمل',
				'st_cancelled'       => 'ملغي',
				'st_refunded'        => 'مسترجع',
				'st_failed'          => 'فشل الدفع',
				'st_out-for-delivery'=> 'خرج للتوصيل',
			],
		];
	}
}
