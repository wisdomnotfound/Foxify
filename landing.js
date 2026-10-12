/* ========================================
   FOXIFY — HOLOGRAPHIC MERCH SCANNER
   ======================================== */

const products = [
    {
        name: "CITE INTRAMS",
        description:
            "Official CITE intramural merchandise for students and college activities.",
        image: "images/cite-intrams.png"
    },

    {
        name: "CITE LANYARD",
        description:
            "Official CITE lanyard designed for students and everyday school use.",
        image: "images/cite-lanyard.png"
    },

    {
        name: "CITE UNIFORM",
        description:
            "Official CITE uniform designed for CITE students.",
        image: "images/cite-uniform.png"
    }
];


/* ========================================
   ELEMENTS
   ======================================== */

const merchObject =
    document.getElementById("merchObject");

const productName =
    document.getElementById("productName");

const productDescription =
    document.getElementById("productDescription");

const productNumber =
    document.getElementById("productNumber");

const nextBtn =
    document.getElementById("nextBtn");


let currentProduct = 0;


/* ========================================
   SHOW PRODUCT
   ======================================== */

function showProduct(index) {

    const product = products[index];

    /* Start hologram transition */
    merchObject.classList.add("change");

    setTimeout(() => {

        /* Create REAL PRODUCT IMAGE */
        merchObject.innerHTML = `
            <img
                src="${product.image}"
                alt="${product.name}"
                class="hologram-product"
            />
        `;

        /* Update information */
        productName.textContent =
            product.name;

        productDescription.textContent =
            product.description;

        productNumber.textContent =
            `0${index + 1} / 0${products.length}`;

    }, 200);


    /* Finish transition */

    setTimeout(() => {

        merchObject.classList.remove("change");

    }, 500);
}


/* ========================================
   NEXT PRODUCT
   ======================================== */

function nextProduct() {

    currentProduct++;

    if (currentProduct >= products.length) {
        currentProduct = 0;
    }

    showProduct(currentProduct);
}


/* ========================================
   NEXT BUTTON
   ======================================== */

nextBtn.addEventListener(
    "click",
    nextProduct
);


/* ========================================
   KEYBOARD CONTROL
   ======================================== */

document.addEventListener(
    "keydown",
    (event) => {

        if (event.key === "ArrowRight") {
            nextProduct();
        }

        if (event.key === "ArrowLeft") {

            currentProduct--;

            if (currentProduct < 0) {
                currentProduct = products.length - 1;
            }

            showProduct(currentProduct);
        }
    }
);


/* ========================================
   NAVIGATION
   ======================================== */

const navigationLinks =
    document.querySelectorAll(
        '.navbar nav a[href^="#"]'
    );


navigationLinks.forEach((link) => {

    link.addEventListener(
        "click",
        (event) => {

            event.preventDefault();

            const targetId =
                link.getAttribute("href");

            const target =
                document.querySelector(targetId);

            if (target) {

                target.scrollIntoView({
                    behavior: "smooth"
                });

            }

        }
    );

});


/* ========================================
   START
   ======================================== */

showProduct(currentProduct);