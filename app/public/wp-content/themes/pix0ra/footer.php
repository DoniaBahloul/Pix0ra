<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<footer class="px-footer">
	<div class="px-container px-footer-inner">
		<div>
			<strong>PIX0RA</strong> — Contemporary Streetwear · Sfax, Tunisia
		</div>
		<div>
			Powered by WordPress &amp; Dolibarr ERP · &copy; <?php echo esc_html( date_i18n( 'Y' ) ); ?> Pix0ra
		</div>
	</div>
</footer>

<div class="px-modal" id="pxOrderModal" role="dialog" aria-modal="true" aria-labelledby="pxModalTitle">
	<div class="px-modal-box">
		<div class="px-modal-head">
			<h3 id="pxModalTitle">Order / Inquiry</h3>
			<button type="button" class="px-close" id="pxModalClose" aria-label="Close">&times;</button>
		</div>
		<form class="px-form" id="pxOrderForm">
			<input type="hidden" name="product_id" id="pxProdId">
			<input type="hidden" name="product_ref" id="pxProdRef">
			<input type="hidden" name="product_label" id="pxProdLabel">

			<div class="px-field">
				<label>Selected Piece</label>
				<input type="text" id="pxProdDisplay" readonly>
			</div>

			<div class="px-row-2">
				<div class="px-field">
					<label for="pxSize">Size</label>
					<select name="size" id="pxSize">
						<option value="S">S</option>
						<option value="M">M</option>
						<option value="L" selected>L</option>
						<option value="XL">XL</option>
						<option value="XXL">XXL</option>
					</select>
				</div>
				<div class="px-field">
					<label for="pxQty">Quantity</label>
					<input type="number" name="qty" id="pxQty" min="1" max="20" value="1" required>
				</div>
			</div>

			<div class="px-field">
				<label for="pxName">Full Name</label>
				<input type="text" name="name" id="pxName" placeholder="Your name" required>
			</div>

			<div class="px-field">
				<label for="pxContact">Phone or Email</label>
				<input type="text" name="contact" id="pxContact" placeholder="+216 XX XXX XXX or email" required>
			</div>

			<div class="px-field">
				<label for="pxNotes">Delivery / Notes (optional)</label>
				<textarea name="notes" id="pxNotes" rows="2" placeholder="Sfax pickup or delivery address..."></textarea>
			</div>

			<div class="px-msg" id="pxOrderMsg"></div>
			<button type="submit" class="px-btn px-btn-primary" id="pxOrderSubmit">Send Order Request</button>
		</form>
	</div>
</div>

<?php wp_footer(); ?>
</body>
</html>
